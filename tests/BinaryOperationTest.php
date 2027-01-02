<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Variable;
use PhpParser\PrettyPrinter\Standard;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Union;

use function array_map;
use function hrtime;
use function implode;
use function range;
use function sort;
use function str_repeat;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;
use const SORT_STRING;

final class BinaryOperationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testGMPOperations(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                $a = gmp_init(2);
                $b = gmp_init(4);
                $c = $a + $b;
                $d = $c + 3;
                echo $d;
                $f = $a / $b;
                $g = $a ** $b;
                $h = $a % $b;

                $i = 6 + $b;
                $j = 6 - $b;
                $k = 6 * $b;
                $l = 6 / $b;
                $m = 6 ** $b;
                $n = 6 % $b;

                $o = $a + 6;
                $p = $a - 6;
                $q = $a * 6;
                $r = $a / 6;
                $s = $a ** 6;
                $t = $a % 6;

                $u = -$a;
                $v = +$a;',
        );

        $assertions = [
            '$a' => 'GMP',
            '$b' => 'GMP',
            '$c' => 'GMP',
            '$d' => 'GMP',
            '$f' => 'GMP',
            '$g' => 'GMP',
            '$h' => 'GMP',
            '$i' => 'GMP',
            '$j' => 'GMP',
            '$k' => 'GMP',
            '$l' => 'GMP',
            '$m' => 'GMP',
            '$n' => 'GMP',
            '$o' => 'GMP',
            '$p' => 'GMP',
            '$q' => 'GMP',
            '$r' => 'GMP',
            '$s' => 'GMP',
            '$t' => 'GMP',
            '$u' => 'GMP',
            '$v' => 'GMP',
        ];

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $actual_vars = [];
        foreach ($assertions as $var => $_) {
            if (isset($context->vars_in_scope[$var])) {
                $actual_vars[$var] = (string)$context->vars_in_scope[$var];
            }
        }

        $this->assertSame($assertions, $actual_vars);
    }

    public function testDecimalOperations(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                $a = new \Decimal\Decimal(2);
                $b = new \Decimal\Decimal(4);
                $c = $a + $b;
                $d = $c + 3;
                echo $d;
                $f = $a / $b;
                $g = $a ** $b;
                $h = $a % $b;

                $i = 6 + $b;
                $j = 6 - $b;
                $k = 6 * $b;
                $l = 6 / $b;
                $m = 6 ** $b;
                $n = 6 % $b;

                $o = $a + 6;
                $p = $a - 6;
                $q = $a * 6;
                $r = $a / 6;
                $s = $a ** 6;
                $t = $a % 6;',
        );

        $assertions = [
            '$a' => 'Decimal\\Decimal',
            '$b' => 'Decimal\\Decimal',
            '$c' => 'Decimal\\Decimal',
            '$d' => 'Decimal\\Decimal',
            '$f' => 'Decimal\\Decimal',
            '$g' => 'Decimal\\Decimal',
            '$h' => 'Decimal\\Decimal',
            '$i' => 'Decimal\\Decimal',
            '$j' => 'Decimal\\Decimal',
            '$k' => 'Decimal\\Decimal',
            '$l' => 'Decimal\\Decimal',
            '$m' => 'Decimal\\Decimal',
            '$n' => 'Decimal\\Decimal',
            '$o' => 'Decimal\\Decimal',
            '$p' => 'Decimal\\Decimal',
            '$q' => 'Decimal\\Decimal',
            '$r' => 'Decimal\\Decimal',
            '$s' => 'Decimal\\Decimal',
            '$t' => 'Decimal\\Decimal',
        ];

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $actual_vars = [];
        foreach ($assertions as $var => $_) {
            if (isset($context->vars_in_scope[$var])) {
                $actual_vars[$var] = (string)$context->vars_in_scope[$var];
            }
        }

        $this->assertSame($assertions, $actual_vars);
    }

    public function testMatchOnBoolean(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class a {}
                class b {}
                /** @var a|b */
                $obj = new a;

                $result1 = match (true) {
                    $obj instanceof a => 123,
                    $obj instanceof b => 321,
                };
                $result2 = match (false) {
                    $obj instanceof a => 123,
                    $obj instanceof b => 321,
                };
            ',
        );

        $assertions = [
            '$obj' => 'a|b',
            '$result1' => '123|321',
            '$result2' => '123|321',
        ];

        $context = new Context();

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile('somefile.php', $context);

        $actual_vars = [];
        foreach ($assertions as $var => $_) {
            if (isset($context->vars_in_scope[$var])) {
                $actual_vars[$var] = $context->vars_in_scope[$var]->getId(true);
            }
        }

        $this->assertSame($assertions, $actual_vars);
    }

    public function testStrictTrueEquivalence(): void
    {
        $config = Config::getInstance();
        $config->allow_bool_to_literal_bool_comparison = false;

        $this->addFile(
            'somefile.php',
            '<?php
                function returnsABool(): bool {
                    return rand(1, 2) === 1;
                }

                if (returnsABool() === true) {
                    echo "hi!";
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('RedundantIdentityWithTrue');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStringFalseInequivalence(): void
    {
        $config = Config::getInstance();
        $config->allow_bool_to_literal_bool_comparison = false;

        $this->addFile(
            'somefile.php',
            '<?php
                function returnsABool(): bool {
                    return rand(1, 2) === 1;
                }

                if (returnsABool() !== false) {
                    echo "hi!";
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('RedundantIdentityWithTrue');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictTrueEquivalenceOfAComparison(): void
    {
        $config = Config::getInstance();
        $config->allow_bool_to_literal_bool_comparison = false;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(int $i): void {
                    if (($i === 3) === true) {
                        echo "hi!";
                    }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('RedundantIdentityWithTrue');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testComparisonWithABoolConstantIsNoRedundantIdentityWithTrue(): void
    {
        $config = Config::getInstance();
        $config->allow_bool_to_literal_bool_comparison = false;

        $this->addFile(
            'somefile.php',
            '<?php
                const YES = true;
                const NO = false;

                final class Flags {
                    public const ON = true;
                }

                function f(bool $b, int $i): void {
                    if ($b === YES) {}
                    if ($b !== NO) {}
                    if (Flags::ON === $b) {}
                    if (($i > 0) === YES) {}
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDifferingNumericLiteralTypesAdditionInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    $a = 5 + 4.1;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullOrFalseWithAFloatMixesNoIntAndFloatInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param float|false $float_or_false */
                function f(?float $nullable, $float_or_false): float {
                    /** @psalm-suppress PossiblyNullOperand, PossiblyFalseOperand */
                    return $nullable * 2.5 + ($float_or_false - 1.5);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAppendOfAFloatWithACompoundAssignmentInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param list<float> $sums
                 * @return list<float>
                 */
                function add(array $sums, float $f): array {
                    $sums[] += $f;
                    $sums[] -= 1.5;
                    $sums[] *= $f;
                    $sums[] /= 1.5;

                    return $sums;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAppendOfAnIntComputedWithAFloatInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<int> $list */
                function add(array $list, float $f): void {
                    $list[] %= $f;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Cannot process ints and floats in strict binary operands mode');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAppendOfANumericStringWithACompoundAssignmentInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param list<int|float> $sums
                 * @param numeric-string $n
                 */
                function add(array $sums, string $n): void {
                    $sums[] += $n;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Cannot process numeric types together in strict binary operands mode');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDifferingNumericTypesAdditionInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @var float */
                $b = 4.1;
                $a = 5 + $b;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testModuloOfAFloatByZeroStillReportsTheStrictOperandIssue(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(float $x, int $n): void {
                    $a = $x % 0;
                    $b = $n / -0.0;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPowOfDifferingNumericLiteralTypesInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    $a = 1.5 ** 10;
                    $b = 2 ** 0.5;
                    $c = 2 ** 3;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPowOfDifferingNumericTypesInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    /**
                     * @param int|float $number
                     * @param numeric $numeric
                     */
                    function f(int $int, float $float, $number, $numeric): void {
                        echo $int ** $float;
                        echo $float ** $int;
                        echo $number ** $int;
                        echo $numeric ** $int;
                        $int **= $float;
                        $float **= $int;
                    }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPowOfNonNumericTypesInStrictModeIsStillReported(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    function f(string $s): void {
                        echo $s ** 2;
                    }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDifferingNumericTypesMultiplicationInStrictModeIsStillReported(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    function f(int $int, float $float): void {
                        echo $int * $float;
                    }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConcatenationWithIntInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    $a = "hi" . 5;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConcatenationWithArrayKeyInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    interface I {
                        /** @return array-key */
                        public function t();
                    }

                    function test(I $i): void {
                        $a = "hi" . $i->t();
                    }
                    ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConcatenationWithAllowedUnionTypeInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    interface I {
                        /** @return int|string */
                        public function t();
                    }

                    function test(I $i): void {
                        $a = "hi" . $i->t();
                    }
                    ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testConcatenationWithBadUnionTypeInStrictMode(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    interface I {
                        /** @return int|float */
                        public function t();
                    }

                    function test(I $i): void {
                        $a = "hi" . $i->t();
                    }
                    ',
        );
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @param list<array{int, string}> $expected_issues
     */
    #[DataProvider('providerConcatenationWithAnOperandValidForSomeTypes')]
    public function testConcatenationWithAnOperandValidForSomeTypes(bool $strict, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->strict_binary_operands = $strict;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Cart {}
                final class Name {
                    /** @psalm-mutation-free */
                    public function __toString(): string {
                        return "name";
                    }
                }

                /**
                 * @param int|list<int> $int_or_list
                 * @param int|Cart $int_or_object
                 * @param list<int>|Cart $list_or_object
                 * @param array-key|list<int> $key_or_list
                 * @param int|float $number
                 * @param bool|list<int> $bool_or_list
                 * @param int|Name $int_or_name
                 * @param float|bool $float_or_bool
                 */
                function test(
                    $int_or_list,
                    $int_or_object,
                    $list_or_object,
                    $key_or_list,
                    $number,
                    $bool_or_list,
                    $int_or_name,
                    $float_or_bool
                ): void {
                    echo "a: " . $int_or_list;
                    echo "b: " . $int_or_object;
                    echo "c: " . $list_or_object;
                    echo "d: " . $key_or_list;
                    echo "e: " . $number;
                    echo "f: " . $bool_or_list;
                    echo "g: " . $int_or_name;
                    echo "h: " . $float_or_bool;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return array<string, array{bool, list<array{int, string}>}>
     * @psalm-pure
     */
    public static function providerConcatenationWithAnOperandValidForSomeTypes(): array
    {
        return [
            'strict' => [
                true,
                [
                    [30, 'PossiblyInvalidOperand'],
                    [31, 'PossiblyInvalidOperand'],
                    [32, 'InvalidOperand'],
                    [33, 'PossiblyInvalidOperand'],
                    [34, 'PossiblyInvalidOperand'],
                    [35, 'InvalidOperand'],
                    [36, 'ImplicitToStringCast'],
                    [37, 'InvalidOperand'],
                ],
            ],
            'notStrict' => [
                false,
                [
                    [30, 'PossiblyInvalidOperand'],
                    [31, 'PossiblyInvalidOperand'],
                    [32, 'InvalidOperand'],
                    [33, 'PossiblyInvalidOperand'],
                    [35, 'PossiblyInvalidOperand'],
                ],
            ],
        ];
    }

    public function testConcatenationWithIgnoredNullOrFalseInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @return int|string|null
                 * @psalm-ignore-nullable-return
                 */
                function nullableUnion() {
                    return rand(0, 1) ? 80 : (rand(0, 1) ? "http" : null);
                }

                /**
                 * @return int|string|false
                 * @psalm-ignore-falsable-return
                 */
                function falsableUnion() {
                    return rand(0, 1) ? 80 : (rand(0, 1) ? "http" : false);
                }

                /**
                 * @return int|null
                 * @psalm-ignore-nullable-return
                 */
                function nullableInt() {
                    return rand(0, 1) ? 80 : null;
                }

                echo "a: " . nullableUnion();
                echo nullableUnion() . " is a";
                echo "b: " . falsableUnion();
                echo falsableUnion() . " is b";
                echo "c: " . nullableInt();',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->addToAssertionCount(1);
    }

    public function testUnaryMinusUsesOnlyAcceptableOperandParts(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @return array|int */
                function intOrArray() { return 1; }
                /** @return array|float */
                function floatOrArray() { return 1.5; }
                $int = -intOrArray();
                $float = -floatOrArray();',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        self::assertSame('int', $context->vars_in_scope['$int']->getId());
        self::assertSame('float', $context->vars_in_scope['$float']->getId());
        $message = 'Cannot perform unary - with a non-numeric type array<array-key, mixed>';
        self::assertSame(
            [
                [6, 24, 'PossiblyInvalidOperand', $message],
                [7, 26, 'PossiblyInvalidOperand', $message],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type, $issue->message],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testUnaryMinusOfAnArrayInAClassConstant(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                class C {
                    const NEGATED_ARRAY = -[1];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $storage = $this->project_analyzer->getCodebase()->classlike_storage_provider->get('C');
        self::assertNull($storage->constants['NEGATED_ARRAY']->inferred_type);
        self::assertSame(
            [[3, 43, 'InvalidOperand', 'Cannot perform unary - with a non-numeric type list{1}']],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type, $issue->message],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConcatenationWithNullOrFalseOnlyReportsNullAndFalseOperand(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->strict_binary_operands = true;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param int|string|null $b
                 * @param int|false $c
                 * @param int|string|false $d
                 */
                function test(?int $a, $b, $c, $d): void {
                    echo "a: " . $a;
                    echo "b: " . $b;
                    echo "c: " . $c;
                    echo "d: " . $d;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [8, 'PossiblyNullOperand'],
                [9, 'PossiblyNullOperand'],
                [10, 'PossiblyFalseOperand'],
                [11, 'PossiblyFalseOperand'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConcatenationWithIgnoredNullableFloatInStrictMode(): void
    {
        Config::getInstance()->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @return float|null
                 * @psalm-ignore-nullable-return
                 */
                function ratio() {
                    return rand(0, 1) ? 0.5 : null;
                }

                echo "ratio: " . ratio();',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'InvalidOperand - somefile.php:10:34 - Cannot concatenate with a float|null',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullableLeftOperandOfSmallerThan(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i): bool {
                    return $i < 10;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullOperand - somefile.php:3:28 - Left operand cannot be nullable, got int|null');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullableRightOperandOfGreaterThan(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i): bool {
                    return 10 > $i;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullOperand - somefile.php:3:33 - Right operand cannot be nullable, got int|null');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullableOperandOfSmallerOrEqual(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i): bool {
                    return $i <= 10;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullableOperandOfGreaterOrEqual(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i): bool {
                    return $i >= 10;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyNullOperand');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullOperandOfComparison(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(): bool {
                    return null < 10;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullOperand - somefile.php:3:28 - Left operand cannot be null');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullRightOperandOfComparison(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(): bool {
                    return 10 < null;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullOperand - somefile.php:3:33 - Right operand cannot be null');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullableComparisonIsAllowedByDefault(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i): bool {
                    return $i < 10 || 20 <= $i;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->addToAssertionCount(1);
    }

    public function testNarrowedComparisonInStrictNullableMode(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i, int $j): bool {
                    if ($i === null) {
                        return false;
                    }
                    return $i < 10 && $j >= 5 && $i == null;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->addToAssertionCount(1);
    }

    public function testNullEqualityIsAllowedInStrictNullableMode(): void
    {
        Config::getInstance()->strict_nullable_comparison = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(?int $i, ?int $j): bool {
                    return $i == $j || $i === null || $i != null || $i !== $j;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->addToAssertionCount(1);
    }

    public function testImplicitStringConcatenation(): void
    {
        $config = Config::getInstance();
        $config->strict_binary_operands = true;

        $this->addFile(
            'somefile.php',
            '<?php
                    interface I {
                        public function __toString();
                    }

                    function takesI(I $i): void
                    {
                        $a = $i . "hello";
                    }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('ImplicitToStringCast');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCoalesceNarrowsWhatItsLeftOperandReadsOnlyIfItNeverReturns(): void
    {
        Config::getInstance()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Node {
                    public int $size = 1;

                    public function limit(): ?int {
                        return rand(0, 1) ? $this->size : null;
                    }
                }

                function number(): int {
                    return 1;
                }

                function returns(?Node $node): int {
                    $limit = $node?->limit() ?? 1;

                    return $limit + $node->size;
                }

                function alwaysSet(): int {
                    return number() ?? throw new Exception();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());

        self::assertSame(
            [
                '17: PossiblyNullPropertyFetch',
                '17: PossiblyNullOperand',
                '21: RedundantCondition',
                '21: TypeDoesNotContainNull',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type,
                IssueBuffer::getIssuesDataForFile('somefile.php'),
            ),
        );
    }

    public function testCoalesceOfACallThatGivesNothingOrIsNeverNullIsReported(): void
    {
        Config::getInstance()->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Queue {
                    public function ackVoid(): void {}

                    public function ackBool(): bool {
                        return true;
                    }

                    public function ackNullable(): ?bool {
                        return null;
                    }
                }

                function ackVoid(Queue $queue): bool {
                    return $queue->ackVoid() ?? true;
                }

                function ackBool(Queue $queue): bool {
                    return $queue->ackBool() ?? true;
                }

                function ackNullable(Queue $queue): bool {
                    return $queue->ackNullable() ?? true;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());

        self::assertSame(
            [
                '15: TypeDoesNotContainType: Type null for $queue->ackVoid() is always null, so its negation can '
                    . 'never be true',
                '19: RedundantCondition: Type bool for $queue->ackBool() is never null',
                '19: TypeDoesNotContainNull: Cannot resolve types for $queue->ackBool() - bool does not contain null',
            ],
            array_map(
                static fn(IssueData $issue): string =>
                    $issue->line_from . ': ' . $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile('somefile.php'),
            ),
        );
    }

    public function testPluginsSeeAnOperationThatIsAnOperandOfAnother(): void
    {
        $hook = new class implements BeforeExpressionAnalysisInterface, AfterExpressionAnalysisInterface {
            /** @var list<string> */
            public static array $before = [];

            /** @var list<string> */
            public static array $after = [];

            #[Override]
            public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof BinaryOp) {
                    self::$before[] = (new Standard())->prettyPrintExpr($expr);
                }

                return null;
            }

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof BinaryOp) {
                    self::$after[] = (new Standard())->prettyPrintExpr($expr);
                }

                return null;
            }
        };

        $hook::$before = [];
        $hook::$after = [];
        $this->testConfig->eventDispatcher->before_expression_checks[] = $hook::class;
        $this->testConfig->eventDispatcher->after_expression_checks[] = $hook::class;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(int $a, int $b, string $s, string $t): void {
                    $x = ($a == $b) == ($s == $t);
                    $y = ($a + 1) * $b;
                    $z = $s . $t . $s;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());

        $this->assertSame(
            ['($a == $b) == ($s == $t)', '$a == $b', '$s == $t', '($a + 1) * $b', '$a + 1', '$s . $t . $s', '$s . $t'],
            $hook::$before,
        );
        $this->assertSame(
            ['$a == $b', '$s == $t', '($a == $b) == ($s == $t)', '$a + 1', '($a + 1) * $b', '$s . $t', '$s . $t . $s'],
            $hook::$after,
        );
    }

    public function testPluginsSeeANegationAfterItsAnalysis(): void
    {
        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var list<string> */
            public static array $after = [];

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof BooleanNot || $expr instanceof Variable && $expr->name === 'a') {
                    self::$after[] = (new Standard())->prettyPrintExpr($expr);
                }

                return null;
            }
        };

        $hook::$after = [];
        $this->testConfig->eventDispatcher->after_expression_checks[] = $hook::class;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(bool $a): void {
                    $x = !$a;
                    $y = !!$a;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());

        $this->assertSame(['$a', '!$a', '$a', '!$a', '!!$a'], $hook::$after);
    }

    public function testArithmeticOnLargeUnionsOfLiteralsCombinesTheResultsOnce(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var ' . implode('|', range(0, 249)) . ' */
                $a = $GLOBALS["a"];

                $sum = $a + $a;',
        );

        $context = new Context();

        $start = hrtime(true);
        $this->analyzeFile('somefile.php', $context);
        $nanoseconds = hrtime(true) - $start;

        $this->assertSame(implode('|', range(0, 498)), $context->vars_in_scope['$sum']->getId());
        // combining each of the 62 500 results into the hundreds of results before it takes tens of seconds
        $this->assertLessThan(5_000_000_000, $nanoseconds);
    }

    public function testArithmeticOfLiteralsGivingMoreResultsThanTheLiteralLimitGivesTheirRange(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var ' . implode('|', range(0, 64)) . ' */
                $a = $GLOBALS["a"];
                /** @var ' . implode('|', range(0, 6400, 100)) . ' */
                $b = $GLOBALS["b"];
                /** @var ' . implode('|', range(-64, 0)) . ' */
                $negative = $GLOBALS["negative"];
                /** @var ' . implode('|', range(-6400, 0, 100)) . ' */
                $negative_hundreds = $GLOBALS["negative_hundreds"];
                /** @var ' . implode('|', range(-32, 32)) . ' */
                $both_signs = $GLOBALS["both_signs"];

                $sum = $a + $b;
                $difference = $a - $b;
                $product = $a * $b;
                $negative_product = $negative * $b;
                $product_of_negatives = $negative * $negative_hundreds;
                $product_of_both_signs = $both_signs * $b;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('int<0, 6464>', $context->vars_in_scope['$sum']->getId());
        $this->assertSame('int<-6400, 64>', $context->vars_in_scope['$difference']->getId());
        $this->assertSame('int<0, 409600>', $context->vars_in_scope['$product']->getId());
        $this->assertSame('int<-409600, 0>', $context->vars_in_scope['$negative_product']->getId());
        $this->assertSame('int<0, 409600>', $context->vars_in_scope['$product_of_negatives']->getId());
        $this->assertSame('int<-204800, 204800>', $context->vars_in_scope['$product_of_both_signs']->getId());
    }

    public function testArithmeticOfLiteralsKeepsUpToTheLiteralLimitOfResults(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var ' . implode('|', range(0, 255)) . ' */
                $a = $GLOBALS["a"];
                /** @var ' . implode('|', range(0, 256)) . ' */
                $b = $GLOBALS["b"];
                /** @var 0|1|256 */
                $c = $GLOBALS["c"];

                $as_many_as_the_limit = $a + $c;
                $one_more = $b + $c;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame(
            implode('|', range(0, 511)),
            self::sortedIntLiterals($context->vars_in_scope['$as_many_as_the_limit']),
        );
        $this->assertSame('int<0, 512>', $context->vars_in_scope['$one_more']->getId());
    }

    public function testArithmeticOfManyLiteralsPastTheBoundsOfAnIntKeepsTheFloat(): void
    {
        $near_the_max = array_map(static fn(int $step): int => PHP_INT_MAX - 30_000 + 1_000 * $step, range(0, 30));

        $this->addFile(
            'somefile.php',
            '<?php
                /** @var ' . implode('|', $near_the_max) . ' */
                $a = $GLOBALS["a"];
                /** @var ' . implode('|', range(0, 256)) . ' */
                $b = $GLOBALS["b"];

                $sum = $a + $b;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertTrue($context->vars_in_scope['$sum']->hasFloat());
    }

    public function testBitwiseOperationInALoopKeepsUpToTheLiteralLimit(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var ' . implode('|', range(0, 16)) . ' */
                $a = $GLOBALS["a"];
                /** @var ' . implode('|', range(0, 32 * 29, 32)) . ' */
                $b = $GLOBALS["b"];
                $or = 0;

                while (rand(0, 1)) {
                    $a = $a;
                    $or = $a | $b;
                }',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $values = [];
        foreach (range(0, 16) as $a) {
            foreach (range(0, 32 * 29, 32) as $b) {
                $values[] = $a | $b;
            }
        }
        sort($values);

        $this->assertSame(implode('|', $values), self::sortedIntLiterals($context->vars_in_scope['$or']));
    }

    public function testAdditionOfShapesKeepsUpToTheLiteralLimit(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @var array{a?: ' . implode('|', range(0, 299)) . '} */
                $optional = $GLOBALS["optional"];
                /** @var array{a: ' . implode('|', range(300, 509)) . '} */
                $shape = $GLOBALS["shape"];
                /** @var array<string, ' . implode('|', range(300, 509)) . '> */
                $array = $GLOBALS["array"];

                $optional_and_shape = $optional + $shape;
                $array_and_optional = $array + $optional;
                $optional_and_array = $optional + $array;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        foreach (['$optional_and_shape', '$array_and_optional', '$optional_and_array'] as $var_id) {
            $shape = $context->vars_in_scope[$var_id]->getSingleAtomic();
            $this->assertInstanceOf(TKeyedArray::class, $shape);
            $this->assertSame(implode('|', range(0, 509)), self::sortedIntLiterals($shape->properties['a']), $var_id);
        }
    }

    /**
     * @psalm-pure
     */
    private static function sortedIntLiterals(Union $type): string
    {
        $values = [];
        foreach ($type->getAtomicTypes() as $atomic) {
            $values[] = $atomic instanceof TLiteralInt ? $atomic->value : $atomic->getId();
        }
        sort($values);

        return implode('|', $values);
    }

    /**
     * @param list<int> $suffixes
     * @psalm-pure
     */
    private static function sortedLiteralUnion(string $prefix, array $suffixes): string
    {
        $literals = array_map(static fn(int $suffix): string => $prefix . $suffix . "'", $suffixes);
        sort($literals, SORT_STRING);

        return implode('|', $literals);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'arithmeticOnUnionsOfLiteralsKeepsEachResult' => [
                'code' => '<?php
                    /** @var 1|3 */
                    $a = $GLOBALS["a"];
                    /** @var 2|4 */
                    $b = $GLOBALS["b"];
                    /** @var 0|-2|5 */
                    $c = $GLOBALS["c"];

                    $minus = $a - $b;
                    $times = $c * $a;
                    $divided = $a / $c;
                    $modulo = $a % $c;
                    $shifted = $a << $c;',
                'assertions' => [
                    '$minus===' => '-3|-1|1',
                    '$times===' => '-6|-2|0|5|15',
                    '$divided===' => 'float(-0.5)|float(-1.5)|float(0.2)|float(0.6)',
                    '$modulo===' => '1|3',
                    '$shifted===' => '1|3|32|96',
                ],
            ],
            'arithmeticOnUnionsOfLiteralsAndOfOtherTypes' => [
                'code' => '<?php
                    /** @var 1|3 */
                    $a = $GLOBALS["a"];
                    /** @var 2|4 */
                    $b = $GLOBALS["b"];
                    /** @var 1|9223372036854775807 */
                    $max = $GLOBALS["max"];
                    /** @var int */
                    $i = $GLOBALS["i"];

                    $plusRange = $a + ($i > 0 ? $i : 7);
                    $minusRange = $a - ($i > 0 ? $b : $i);
                    $overflow = $max + $a;',
                'assertions' => [
                    '$plusRange===' => 'int<2, max>',
                    '$minusRange===' => '-3|-1|int<1, max>',
                    '$overflow===' => '2|4|float(9.223372036854776E+18)',
                ],
            ],
            'arithmeticOnALiteralOrAStringThatMayBeNumeric' => [
                'code' => '<?php
                    /** @var array<string, string> */
                    $query = $GLOBALS["query"];
                    $page = $query["page"] ?? 1;

                    $offset = ($page - 1) * 20;
                    $ratio = 1.5 * $page;
                    $modulo = $page % 5;
                    /** @var numeric-string */
                    $digits = $GLOBALS["digits"];
                    $check = $digits % 97;

                    /** @var float|string */
                    $price = $GLOBALS["price"];
                    /** @var string */
                    $tax = $GLOBALS["tax"];
                    $sum = $price + $tax;
                    $product = $tax * $price;',
                'assertions' => [
                    '$offset===' => 'float|int',
                    '$sum===' => 'float|int',
                    '$product===' => 'float|int',
                    '$ratio===' => 'float',
                    '$modulo===' => 'int<-4, 4>',
                    '$check===' => 'int<-96, 96>',
                ],
                'ignored_issues' => ['InvalidOperand', 'PossiblyInvalidOperand'],
            ],
            'arithmeticOnAnArrayKeyIsAnInt' => [
                'code' => '<?php
                    /** @param array<string> $items */
                    function insertAfter(array $items): void {
                        $key = array_search("x", $items, true);
                        if ($key !== false) {
                            /** @psalm-check-type-exact $next = int */
                            $next = $key + 1;
                            array_splice($items, $next, 0, ["y"]);
                        }
                    }

                    /** @param array<int|string, string> $items */
                    function intOrStringKeys(array $items): void {
                        foreach ($items as $i => $_) {
                            /** @psalm-check-type-exact $next = int */
                            $next = $i + 1;
                        }
                    }

                    /** @param array<int<0, max>|string, string> $items */
                    function rangeOrStringKeys(array $items): void {
                        foreach ($items as $i => $_) {
                            /** @psalm-check-type-exact $next = int<1, max> */
                            $next = $i + 1;
                        }
                    }

                    /** @param array<string> $items */
                    function incrementedKeys(array $items): void {
                        foreach ($items as $i => $_) {
                            $i++;
                            /** @psalm-check-type-exact $next = int */
                            $next = $i + 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidOperand', 'StringIncrement'],
            ],
            'bitwiseOperationOnAnIntRangeOrAStringIsAnInt' => [
                'code' => '<?php
                    /** @var array<string, string> */
                    $options = $GLOBALS["options"];
                    /** @var int */
                    $default = $GLOBALS["default"];

                    $mode = $options["mode"] ?? ($default & 7);
                    $flags = $mode ^ 1;
                    $added = 8 | $mode;
                    $masked = $mode & 12;',
                'assertions' => [
                    '$flags===' => 'int',
                    '$added===' => 'int',
                    '$masked===' => 'int',
                ],
                'ignored_issues' => ['PossiblyInvalidOperand'],
            ],
            'arithmeticOnUnionsOfLiteralsWithMoreResultsThanTheLiteralLimit' => [
                'code' => '<?php
                    /** @var ' . implode('|', range(0, 29)) . ' */
                    $a = $GLOBALS["a"];
                    /** @var ' . implode('|', range(0, 29 * 30, 30)) . ' */
                    $b = $GLOBALS["b"];

                    $nonNegative = $a + $b;
                    $withNegatives = $a - $b;',
                'assertions' => [
                    '$nonNegative===' => 'int<0, 899>',
                    '$withNegatives===' => 'int<-870, 29>',
                ],
            ],
            'arithmeticOnUnionsOfLiteralsPastTheLiteralLimitIsTheRangeOfTheLiterals' => [
                'code' => '<?php
                    /** @var ' . implode('|', [...range(1000, 1028), -5000]) . ' */
                    $a = $GLOBALS["a"];
                    /** @var ' . implode('|', range(0, 870, 30)) . ' */
                    $b = $GLOBALS["b"];

                    $difference = $a - $b;',
                'assertions' => [
                    '$difference===' => 'int<-5870, 1028>',
                ],
            ],
            'concatOfAMixedAndAUnionOfStringLiterals' => [
                'code' => '<?php
                    /** @var mixed */
                    $u = json_decode("1");

                    $a = $u . (rand(0, 1) ? "a" : "b");
                    $b = $u . (rand(0, 1) ? "a" : "");
                ',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'secondArrayUnionKeepsTheRestOfTheArrayForTheOtherKey' => [
                'code' => '<?php
                    /** @var array<string, int> $arr */
                    $arr = [];
                    $arr += ["a" => "x"];
                    $arr += ["b" => "y"];',
                'assertions' => [
                    '$arr===' => 'array{a: \'x\'|int, b: \'y\'|int, ...<string, int>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'multiplyWithAnAccumulatorInALoop' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function multiply(array $xs): void {
                        $r = null;
                        foreach ($xs as $x) {
                            $r = $r === null ? $x : $r * 2;
                        }
                        /** @psalm-check-type-exact $r = float|null */;
                    }',
            ],
            'arrayUnionAssignmentWithAnAccumulatorInALoop' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function plusAssign(array $ids): ?int {
                        $r = null;
                        foreach ($ids as $id) {
                            if ($r === null) {
                                $r = ["a" => $id];
                            } else {
                                $r += ["b" => "x"];
                            }
                        }
                        $a = $r === null ? null : $r["a"];
                        /** @psalm-check-type-exact $a = int|null */;
                        return $a;
                    }',
            ],
            'arrayUnionWithAnAccumulatorOnTheRightInALoop' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function plusOnRight(array $ids): ?int {
                        $r = null;
                        foreach ($ids as $id) {
                            $r = $r === null ? ["a" => $id] : ["b" => "x"] + $r;
                        }
                        $a = $r === null ? null : $r["a"];
                        /** @psalm-check-type-exact $a = int|null */;
                        return $a;
                    }',
            ],
            'arrayUnionWithAnArrayBoundTemplateAndNever' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     */
                    function plusTemplate(bool $skip, array $array, ?array $bottom): void {
                        /** @var never $bottom */
                        $r = $skip ? ["fallback"] : $bottom + $array;
                        /** @psalm-check-type-exact $r = list{\'fallback\'} */;
                    }',
            ],
            'unionOfAClassStringKeyedArrayAndAShapeMayHaveTheKey' => [
                'code' => '<?php
                    /** @param array<class-string, int> $arr */
                    function a(array $arr): void {
                        $r = $arr + [Exception::class => "x"];
                        /** @psalm-check-type-exact $r = array{Exception::class: \'x\'|int, ...<class-string, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionOfAShapeWithAnOptionalClassStringKeyAndAnArrayMayHaveTheKey' => [
                'code' => '<?php
                    /** @param array{Exception::class?: string} $shape */
                    function c(array $shape): void {}

                    /**
                     * @param array{Exception::class?: string} $shape
                     * @param array<class-string, int> $arr
                     */
                    function d(array $shape, array $arr): void {
                        $r = $shape + $arr;
                        /** @psalm-check-type-exact $r = array{Exception::class?: int|string, ...<class-string, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionOfAnArrayAndAShapeHasTheKeysOfTheShape' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function counts(): array {
                        return [];
                    }

                    $withDefault = counts() + ["total" => 0];
                    $maybeDefault = counts() + (rand(0, 1) ? ["total" => 0] : []);
                    $options = [];
                    /** @var array<array-key, mixed> $options */
                    $options += ["debug" => false];',
                'assertions' => [
                    '$withDefault===' => 'array{total: int, ...<string, int>}',
                    '$maybeDefault===' => 'array{total?: int, ...<string, int>}',
                    '$options===' => 'array{debug: false|mixed, ...<array-key, mixed>}',
                ],
            ],
            'unionOfAShapeAndAnArrayTakesValuesOnlyUnderKeysTheArrayMayHave' => [
                'code' => '<?php
                    /** @var list{list<string>, string} $pair */
                    $pair = [[], ""];
                    /** @var array<string, object> $named */
                    $named = [];
                    /** @var array<int, int> $numbered */
                    $numbered = [];
                    /** @var array{0?: string, a?: string} $optional */
                    $optional = [];
                    $a = $named + $pair;
                    $b = $numbered + $pair;
                    $c = $optional + $named;
                    $d = $optional + $numbered;',
                'assertions' => [
                    '$a===' => 'array{0: list<string>, 1: string, ...<string, object>}',
                    '$b===' => 'array{0: int|list<string>, 1: int|string, ...<int, int>}',
                    '$c===' => 'array{0?: string, a?: object|string, ...<string, object>}',
                    '$d===' => 'array{0?: int|string, a?: string, ...<int, int>}',
                ],
            ],
            'unionOfAShapeAndAnArrayKeepsTheKeysOfTheShape' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function extra(): array {
                        return [];
                    }

                    $row = ["id" => "a", "name" => "b"] + extra();
                    $id = $row["id"];
                    /** @var array{id?: string} $partial */
                    $merged = $partial + extra();
                    /** @var list<int> $ints */
                    $list = $ints + extra();
                    $byClass = [Exception::class => 1] + extra();
                    $fromClass = extra() + [Exception::class => 1];',
                'assertions' => [
                    '$row===' => 'array{id: \'a\', name: \'b\', ...<string, int>}',
                    '$id===' => '\'a\'',
                    '$merged===' => 'array{id?: int|string, ...<string, int>}',
                    '$list===' => 'array<int<0, max>|string, int>',
                    '$byClass===' => 'array{Exception::class: 1, ...<string, int>}',
                    '$fromClass===' => 'array{Exception::class: int, ...<string, int>}',
                ],
            ],
            'unionOfShapesKeepsTheirClassStringKeys' => [
                'code' => '<?php
                    /** @var array{Exception?: int} $optional */
                    $optional = [];

                    $both = [Exception::class => 1] + [Error::class => 2];
                    $left = [Exception::class => 1] + ["Exception" => 2, "a" => 3];
                    $right = ["a" => 3] + [Exception::class => 1];
                    $string = $optional + [Exception::class => "a"];',
                'assertions' => [
                    '$both===' => 'array{Error::class: 2, Exception::class: 1}',
                    '$left===' => 'array{Exception::class: 1, a: 3}',
                    '$right===' => 'array{Exception::class: 1, a: 3}',
                    '$string===' => 'array{Exception: \'a\'|int}',
                ],
            ],
            'powOfIntsWithAnExponentThatMayBeNegativeIsAFloatOrInt' => [
                'code' => '<?php
                    /** @var int $base */
                    $base = 2;
                    /** @var int $exponent */
                    $exponent = 3;

                    $variable = $base ** $exponent;
                    $literalBase = 2 ** $exponent;
                    $literalExponent = $base ** 2;
                    $negativeExponent = $base ** -1;',
                'assertions' => [
                    '$variable===' => 'float|int',
                    '$literalBase===' => 'float|int',
                    '$literalExponent===' => 'int<0, max>',
                    '$negativeExponent===' => 'float',
                ],
            ],
            'operationOfAnIntAndALiteralIsAsPreciseAsThatOfARange' => [
                'code' => '<?php
                    /** @var int $int */
                    $int = 2;

                    $square = $int ** 2;
                    $cube = $int ** 3;
                    $one = $int ** 0;
                    $zero = $int * 0;
                    $double = $int * 2;
                    $sum = $int + 1;
                    $difference = 1 - $int;
                    $shift = 1 << $int;
                    $or = $int | 1;',
                'assertions' => [
                    '$square===' => 'int<0, max>',
                    '$cube===' => 'int',
                    '$one===' => '1',
                    '$zero===' => 'int<0, 0>',
                    '$double===' => 'int',
                    '$sum===' => 'int',
                    '$difference===' => 'int',
                    '$shift===' => 'int',
                    '$or===' => 'int',
                ],
            ],
            'literalsALoopChangesAreNotComputed' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        $product = $sum = $string = 1;
                        $shift = 2;
                        $power = 3;
                        $difference = 5;
                        $modulo = 7;

                        foreach ($list as $_) {
                            $product = $product * 2;
                            $sum = $sum + $product;
                            $shift = $shift << 1;
                            $power = $power ** 2;
                            $difference = $difference - 1;
                            $modulo = $modulo % 3;
                            $string = $string * "2";
                        }

                        /** @psalm-check-type-exact $product = int<1, max> */;
                        /** @psalm-check-type-exact $sum = 1|int<3, max> */;
                        /** @psalm-check-type-exact $shift = int */;
                        /** @psalm-check-type-exact $power = int<1, max> */;
                        /** @psalm-check-type-exact $difference = int */;
                        /** @psalm-check-type-exact $modulo = 7|int<0, 2> */;
                        /** @psalm-check-type-exact $string = int<1, max> */;
                    }',
            ],
            'comparisonNarrowsTheBoundOfATemplateInTheTypeOfTheVariable' => [
                'code' => '<?php
                    /** @param int<1, max> $n */
                    function positive(int $n): void {}

                    /** @param int<min, 0> $n */
                    function nonPositive(int $n): void {}

                    /** @param int<min, 4> $n */
                    function belowFive(int $n): void {}

                    /** @param int<5, max> $n */
                    function fiveOrMore(int $n): void {}

                    /**
                     * @template T of int
                     * @param T $n
                     */
                    function f(int $n): void {
                        if ($n > 0) {
                            positive($n);
                        } else {
                            nonPositive($n);
                        }

                        if ($n < 5) {
                            belowFive($n);
                        } else {
                            fiveOrMore($n);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'shiftByANumberThatMayNotBeNegativeIsAnInt' => [
                'code' => '<?php
                    /** @param int<-3, 0> $range */
                    function f(int $n, int $any, int $range, bool $b): void {
                        $a = $n << $any;
                        $c = $n << $range;
                        $d = $n >> ($b ? -1 : 1);
                        $e = $n << -0.5;
                        echo $a, $c, $d, $e;
                    }
                    $a = random_int(1, 9) << ($argc > 1 ? -1 : 1);',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],
            'intdivByANumberThatMayNotBeZeroIsAnInt' => [
                'code' => '<?php
                    /** @param int<min, 0> $range */
                    function f(int $n, int $any, int $range, bool $b): void {
                        $a = intdiv($n, $any);
                        $c = intdiv($n, $range);
                        $d = intdiv($n, $b ? 0 : 1);
                        echo $a, $c, $d;
                    }
                    $a = intdiv(random_int(1, 9), 2);
                    $b = intdiv(random_int(1, 9), random_int(0, 3));
                    $i = 0;
                    foreach ([1, 2] as $n) {
                        try {
                            $q = intdiv($n, $i);
                            echo $q;
                        } catch (DivisionByZeroError $_) {
                        }
                        $i++;
                    }',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
            ],
            'shiftOfAnIntRangeInALoopIsNotBounded' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param int<1, 2> $x
                     * @param int<0, 3> $shift
                     */
                    function f(int $x, int $shift): void {
                        $outside = $x << $shift;

                        for ($i = 0; $i < 70; $i++) {
                            $x <<= 1;
                        }

                        /** @psalm-check-type-exact $outside = int<1, 16> */
                        /** @psalm-check-type-exact $x = int */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'comparisonNarrowsTheBoundOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int<0, max>
                     * @param T $n
                     * @return int<2, max>
                     */
                    function greater(int $n): int {
                        return $n > 1 ? $n : 2;
                    }

                    /**
                     * @template T of int<0, max>
                     * @param T $n
                     * @return int<3, max>
                     */
                    function greaterOrEqual(int $n): int {
                        return $n >= 3 ? $n : 3;
                    }

                    /**
                     * @template T of int<0, max>
                     * @param T $n
                     * @return int<0, 4>
                     */
                    function smaller(int $n): int {
                        return $n < 5 ? $n : 4;
                    }

                    /**
                     * @template T of int<0, max>
                     * @param T $n
                     * @return int<0, 6>
                     */
                    function smallerOrEqual(int $n): int {
                        return $n <= 6 ? $n : 6;
                    }',
            ],
            'arithmeticOnATemplateBoundedByAnIntRange' => [
                'code' => '<?php
                    /**
                     * @template T of positive-int|0
                     * @param T $depth
                     */
                    function recursiveFn(int $depth = 1): int {
                        if ($depth > 1) {
                            return recursiveFn($depth - 1);
                        }

                        return 0;
                    }

                    /**
                     * @template T of int<0, max>
                     * @param T $n
                     * @return array{int<-1, max>, int<1, max>, int<0, max>, int<0, max>}
                     */
                    function ops(int $n): array {
                        return [$n - 1, $n + 1, $n * 2, 2 * $n];
                    }

                    /**
                     * @template T of float
                     * @param T $n
                     */
                    function floats(float $n): float {
                        return $n * 2;
                    }',
            ],
            'assignmentInTheRightOperandOfAndMayNotHaveRun' => [
                'code' => '<?php
                    function fetch(): ?float {
                        return rand(0, 1) ? 1.5 : null;
                    }

                    function check(bool $enabled): ?float {
                        $value = 0.0;
                        $matched = $enabled && null !== ($value = fetch());

                        return $value;
                    }

                    $result = check(true);',
                'assertions' => [
                    '$result===' => 'float|null',
                ],
            ],
            'assignmentInTheRightOperandOfAndKeepsTheTypeBeforeIt' => [
                'code' => '<?php
                    function fetch(): ?float {
                        return rand(0, 1) ? 1.5 : null;
                    }

                    function check(bool $enabled): void {
                        $value = 0;
                        $matched = $enabled && null !== ($value = fetch());
                        /** @psalm-check-type-exact $value = 0|float|null */;
                    }',
            ],
            'propertyWrittenInTheRightOperandOfAndMayHaveChangedAfterTheIf' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function andRight(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($c && !$this->load()) {
                                return;
                            }
                            /** @psalm-check-type-exact $this->foo = int|null */;
                        }
                    }',
            ],
            'propertyWrittenInTheRightOperandOfAndMayHaveChangedInTheElse' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function andRight(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($c && !$this->load()) {
                                echo "a";
                            } else {
                                /** @psalm-check-type-exact $this->foo = int|null */;
                            }
                        }
                    }',
            ],
            'propertyWrittenInTheRightOperandOfNestedAndsMayHaveChanged' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function andRight(bool $c, bool $d): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($c && $d && !$this->load()) {
                                return;
                            }
                            /** @psalm-check-type-exact $this->foo = int|null */;
                        }
                    }',
            ],
            'propertyWrittenInTheRightOperandOfAndInAnElseIfMayHaveChanged' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function andRight(bool $c, bool $d): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($d) {
                                echo "a";
                            } elseif ($c && !$this->load()) {
                                return;
                            }
                            /** @psalm-check-type-exact $this->foo = int|null */;
                        }
                    }',
            ],
            'propertyWrittenInTheRightOperandOfXorHasChanged' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function xorRight(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($c xor $this->load()) {
                                return;
                            }
                            /** @psalm-check-type-exact $this->foo = int|null */;
                        }
                    }',
            ],
            'propertyWrittenInTheRightOperandOfAndExpressionMayHaveChanged' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }

                        public function andRight(bool $c): bool {
                            if ($this->foo === null) {
                                return false;
                            }
                            $loaded = $c && $this->load();
                            /** @psalm-check-type-exact $this->foo = int|null */;
                            return $loaded;
                        }
                    }',
            ],
            'getterResultForgottenInTheRightOperandOfAndIsForgottenAfterTheIf' => [
                'code' => '<?php
                    final class A {
                        private ?int $foo = 1;

                        public function getFoo(): ?int {
                            return $this->foo;
                        }

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }
                    }

                    function f(A $a, bool $c): void {
                        if ($a->getFoo() === null) {
                            return;
                        }
                        if ($c && !$a->load()) {
                            return;
                        }
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int|null */;
                    }',
            ],
            'getterResultForgottenInTheRightOperandOfAndExpressionIsForgotten' => [
                'code' => '<?php
                    final class A {
                        private ?int $foo = 1;

                        public function getFoo(): ?int {
                            return $this->foo;
                        }

                        public function load(): bool {
                            $this->foo = null;
                            return true;
                        }
                    }

                    function f(A $a, bool $c): bool {
                        if ($a->getFoo() === null) {
                            return false;
                        }
                        $loaded = $c && $a->load();
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int|null */;
                        return $loaded;
                    }',
            ],
            'mixedArgumentCoercedInTheRightOperandOfAndStaysMixed' => [
                'code' => '<?php
                    function takesArray(array $_a): bool {
                        return true;
                    }

                    /** @param array|null $_a */
                    function takesNullableArray($_a): void {}

                    /** @param mixed $element */
                    function f($element, bool $c): void {
                        $ok = $c && takesArray($element);
                        if (isset($element["v"])) {
                            takesNullableArray($element);
                        }
                    }

                    /** @param mixed $element */
                    function g($element, bool $c): void {
                        if ($c && !takesArray($element)) {
                            return;
                        }
                        if (isset($element["v"])) {
                            takesNullableArray($element);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'variableExtractedInTheRightOperandOfAndMayHaveChanged' => [
                'code' => '<?php
                    function f(bool $c): bool {
                        $x = 1;
                        $ok = $c && extract(["x" => null]);
                        /** @psalm-check-type-exact $x = 1|null */;
                        return $ok;
                    }',
            ],
            'getterResultKeptWhenTheRightOperandOfAndOrOrNeverReturns' => [
                'code' => '<?php
                    final class A {
                        private ?int $foo = 1;

                        public function getFoo(): ?int {
                            return $this->foo;
                        }

                        public function abort(): never {
                            $this->foo = null;
                            throw new Exception();
                        }
                    }

                    function f(A $a, bool $c): void {
                        if ($a->getFoo() === null) {
                            return;
                        }
                        $ok = $c && $a->abort();
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int */;
                        if ($c && $a->abort()) {
                            return;
                        }
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int */;
                    }

                    function g(A $a, bool $c): void {
                        if ($a->getFoo() === null) {
                            return;
                        }
                        $ok = $c || $a->abort();
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int */;
                    }

                    function h(A $a, bool $c): void {
                        if ($a->getFoo() === null) {
                            return;
                        }
                        if ($c || $a->abort()) {
                            echo "a";
                        }
                        $foo = $a->getFoo();
                        /** @psalm-check-type-exact $foo = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyNotWrittenInTheRightOperandOfAndKeepsItsNarrowedType' => [
                'code' => '<?php
                    final class A {
                        /** @var int|null */
                        public $foo = 1;
                        /** @var int|null */
                        public $bar = 1;

                        public function load(): bool {
                            $this->bar = null;
                            return true;
                        }

                        public function andRight(bool $c): void {
                            if ($this->foo === null) {
                                return;
                            }
                            if ($c && !$this->load()) {
                                return;
                            }
                            /** @psalm-check-type-exact $this->foo = int */;
                            $loaded = $c && $this->load();
                            /** @psalm-check-type-exact $this->foo = int */;
                        }
                    }',
            ],
            'coalesceOfAStaticAndASelfPropertyOffset' => [
                'code' => '<?php
                    class Test1
                    {
                        protected static array $var = ["item" => "Test1"];

                        public static function testmethod(string $item): string
                        {
                            return (string) (static::$var[$item] ?? self::$var[$item] ?? "none");
                        }
                    }

                    class Test2 extends Test1
                    {
                        protected static array $var = ["item" => "Test2"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'issetOfAStaticPropertyOffsetNarrowsTheSameFetch' => [
                'code' => '<?php
                    class Cache
                    {
                        protected static array $items = [];

                        public static function get(string $key): string
                        {
                            if (isset(static::$items[$key])) {
                                return (string) static::$items[$key];
                            }

                            return "none";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'offsetsOfAStaticPropertyAreKeptWhenAnotherOffsetOfItIsAssigned' => [
                'code' => '<?php
                    final class Registry
                    {
                        /** @var array<string, array<string, int>> */
                        private static array $cache = [];

                        public static function get(string $class): int
                        {
                            self::$cache[$class] = ["x" => 1];
                            self::$cache[$class]["y"] = 2;
                            $entry = self::$cache[$class];
                            /** @psalm-check-type-exact $entry = array{x: 1, y: 2} */
                            $value = self::$cache[$class]["x"];
                            /** @psalm-check-type-exact $value = 1 */

                            return $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'staticPropertyOfATraitIsIndexedByStaticClassInTheClassUsingIt' => [
                'code' => '<?php
                    interface Coll {}

                    trait HasCollection
                    {
                        /** @var class-string<Coll> */
                        protected static string $collectionClass;

                        /** @var array<class-string<static>, class-string<Coll>> */
                        protected static array $resolved = [];

                        public function newCollection(): Coll
                        {
                            static::$resolved[static::class] ??= static::$collectionClass;

                            return new static::$resolved[static::class]();
                        }
                    }

                    abstract class Model
                    {
                        use HasCollection;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyOfATraitCheckedBeforeItIsCalled' => [
                'code' => '<?php
                    trait ResolvesDumpSource
                    {
                        /** @var callable|null|false */
                        protected static $resolver;

                        public function resolve(): mixed
                        {
                            if (static::$resolver === false) {
                                return null;
                            }

                            if (static::$resolver) {
                                return call_user_func(static::$resolver);
                            }

                            return null;
                        }
                    }

                    abstract class Model
                    {
                        use ResolvesDumpSource;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'assignmentToStaticPropertyKeepsTheNarrowingOfAnUnrelatedClassOne' => [
                'code' => '<?php
                    final class Other
                    {
                        public static ?string $value = null;
                    }

                    final class Holder
                    {
                        protected static ?string $value = null;

                        public static function get(): string
                        {
                            Other::$value = "a";
                            static::$value = null;

                            return Other::$value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'staticPropertyOfStaticPassedByReferenceKeepsTheNarrowingOfAnUnrelatedClassOne' => [
                'code' => '<?php
                    function clear(?string &$s): void {
                        $s = null;
                    }

                    final class Other
                    {
                        public static ?string $value = null;
                    }

                    final class Holder
                    {
                        protected static ?string $value = null;

                        public static function get(): string
                        {
                            Other::$value = "a";
                            clear(static::$value);

                            return Other::$value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'assignmentToStaticPropertyKeepsTheNarrowingOfAParentPropertyItRedeclares' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?string $value = null;
                    }

                    final class Child extends Base
                    {
                        public static ?string $value = null;

                        public static function get(): string
                        {
                            Base::$value = "a";
                            static::$value = null;

                            return Base::$value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'staticPropertyOfStaticPassedByReferenceKeepsTheNarrowingOfAParentPropertyItRedeclares' => [
                'code' => '<?php
                    function clear(?string &$s): void {
                        $s = null;
                    }

                    class Base
                    {
                        public static ?string $value = null;
                    }

                    final class Child extends Base
                    {
                        public static ?string $value = null;

                        public static function get(): string
                        {
                            Base::$value = "a";
                            clear(static::$value);

                            return Base::$value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'parentStaticPropertyTheClassRedeclaresIsTheOneOfTheClassItExtends' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?int $count = null;
                    }

                    final class Child extends Base
                    {
                        public static ?int $count = null;

                        public static function get(): int
                        {
                            parent::$count = 5;

                            return Base::$count;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'parentStaticPropertyTheClassDoesNotRedeclareIsTheSelfOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?int $count = null;
                    }

                    final class Child extends Base
                    {
                        public static function viaSelf(): int
                        {
                            self::$count = 5;

                            return parent::$count;
                        }

                        public static function viaParent(): int
                        {
                            parent::$count = 5;

                            return self::$count;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'staticPropertyGuardedByANullCheckIsNotNullAfterIt' => [
                'code' => '<?php
                    interface Container {}

                    class Locator
                    {
                        /** @var Container|null */
                        protected static $container;

                        public static function getContainer(): Container
                        {
                            if (static::$container === null) {
                                throw new RuntimeException("not initialized");
                            }

                            return static::$container;
                        }

                        public static function getSelfContainer(): Container
                        {
                            if (self::$container === null) {
                                throw new RuntimeException("not initialized");
                            }

                            return self::$container;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'interpolatedValuesThatConvertToStrings' => [
                'code' => '<?php
                    /**
                     * @template T as string
                     * @param T $t
                     */
                    function show($t, int|float|string|bool|null $scalar): string {
                        return "{$t} {$scalar}";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interpolatedTemplatesBoundByTypesThatConvertToStrings' => [
                'code' => '<?php
                    /**
                     * @template TInt of int
                     * @template TStringable of Stringable
                     * @template T of TInt
                     * @param TInt $i
                     * @param TStringable $s
                     * @param T $t
                     */
                    function show($i, $s, $t): string {
                        return "{$i} {$s} {$t}";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interpolatedStringWithAnIntIsNotALiteralUnion' => [
                'code' => '<?php
                    /** @var "a"|"b" $lit */
                    $lit = "a";
                    /** @var int $n */
                    $n = 5;
                    $g = "x$lit$n";',
                'assertions' => [
                    '$g===' => "lowercase-string&non-falsy-string",
                ],
            ],
            'interpolatedStringWithALiteralInt' => [
                'code' => '<?php
                    /** @var "a"|"b" $lit */
                    $lit = "a";
                    $g = "x$lit" . 5;',
                'assertions' => [
                    '$g===' => "'xa5'|'xb5'",
                ],
            ],
            'interpolatedStringWithSeveralUnions' => [
                'code' => '<?php
                    /** @var "a"|"b" $lit */
                    $lit = "a";
                    $g = "x{$lit}y$lit";',
                'assertions' => [
                    '$g===' => "'xaya'|'xayb'|'xbya'|'xbyb'",
                ],
            ],
            'interpolatedStringKeepsTheLiteralsOfAUnion' => [
                'code' => '<?php
                    /** @var "a"|"b" $lit */
                    $lit = "a";
                    $g = "x$lit";
                    $h = "x" . $lit;',
                'assertions' => [
                    '$g===' => "'xa'|'xb'",
                    '$h===' => "'xa'|'xb'",
                ],
            ],
            'zeroToANegativePowerIsAFloat' => [
                'code' => '<?php
                    $a = 0 ** -1;
                    $b = 0.0 ** -2;
                    $c = 0 ** -INF;
                    echo $a, $b, $c;',
                'assertions' => [
                    '$a' => 'float',
                    '$b' => 'float',
                    '$c' => 'float',
                ],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'floatOperandsOutsideTheRangeOfAnIntAreNotFolded' => [
                'code' => '<?php
                    $notANumberModulo = NAN % 3;
                    $infiniteModulo = 3 % INF;
                    $modulo = 7.0 % 4;
                    $bigOr = 1e30 | 1;
                    $infiniteAnd = INF & 1;
                    $notANumberXor = 1 ^ NAN;
                    $bigShiftLeft = 1 << 1e30;
                    $bigShiftRight = -1e30 >> 1;
                    $or = 6.0 | 1;
                    $notANumberNot = ~NAN;
                    $bigNot = ~1e30;
                    $infiniteNot = ~-INF;
                    $not = ~5.0;',
                'assertions' => [
                    '$notANumberModulo===' => 'int',
                    '$infiniteModulo===' => 'int',
                    '$modulo===' => '3',
                    '$bigOr===' => 'int',
                    '$infiniteAnd===' => 'int',
                    '$notANumberXor===' => 'int',
                    '$bigShiftLeft===' => 'int',
                    '$bigShiftRight===' => 'int',
                    '$or===' => '7',
                    '$notANumberNot===' => 'int',
                    '$bigNot===' => 'int',
                    '$infiniteNot===' => 'int',
                    '$not===' => '-6',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],

            'integerOperatorsGiveIntsWhateverTheOperandsAre' => [
                'code' => '<?php
                    /** @var int $int */
                    $int = 1;
                    /** @var float $float */
                    $float = 1.5;
                    /** @var int|float $number */
                    $number = 1;

                    $shiftedByFloat = $int << 1.0;
                    $orWithFloat = $int | 1.0;
                    $andOfFloatAndInt = $float & $int;
                    $xorOfFloats = $float ^ $float;
                    $shiftedFloat = $float >> $float;
                    $orWithNumber = $number | 1;
                    $shiftedNumber = $number << $int;
                    $moduloOfFloat = $int % 1.0;
                    $shiftedBig = (int) 1e30 << 1.0;
                    $orOfBig = (1e30 | 1) | 1.0;',
                'assertions' => [
                    '$shiftedByFloat===' => 'int',
                    '$orWithFloat===' => 'int',
                    '$andOfFloatAndInt===' => 'int',
                    '$xorOfFloats===' => 'int',
                    '$shiftedFloat===' => 'int',
                    '$orWithNumber===' => 'int',
                    '$shiftedNumber===' => 'int',
                    '$moduloOfFloat===' => 'int',
                    '$shiftedBig===' => 'int',
                    '$orOfBig===' => 'int',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],

            'regularAddition' => [
                'code' => '<?php
                    $a = 5 + 4;',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'differingNumericTypesAdditionInWeakMode' => [
                'code' => '<?php
                    $a = 5 + 4.1;',
                'assertions' => [
                    '$a' => 'float',
                ],
            ],
            'modulo' => [
                'code' => '<?php
                    $a = 25 % 2;
                    $b = 25.4 % 2;
                    $c = 25 % 2.5;
                    $d = 25.5 % 2.5;
                    $e = 25 % 1;',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'int',
                    '$d' => 'int',
                    '$e' => 'int',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],
            'moduloOfAnIntByAUnionOfLiteralInts' => [
                'code' => '<?php
                    function getId(): int {
                        return 1234;
                    }

                    /** @return 16|1000 */
                    function getSmallFirst(): int {
                        return 1000;
                    }

                    /** @return 1000|16 */
                    function getBigFirst(): int {
                        return 16;
                    }

                    /** @return -1000|16 */
                    function getNegativeBig(): int {
                        return 16;
                    }

                    $a = getId() % getSmallFirst();
                    $b = getId() % getBigFirst();
                    $c = getId() % getNegativeBig();
                    $d = getId() % (rand(0, 1) ? 1000 : 16);
                    if ($d >= 16) {}',
                'assertions' => [
                    '$a===' => 'int<-999, 999>',
                    '$b===' => 'int<-999, 999>',
                    '$c===' => 'int<-999, 999>',
                    '$d===' => 'int<-999, 999>',
                ],
            ],
            'numericAddition' => [
                'code' => '<?php
                    $a = "5";

                    if (is_numeric($a)) {
                        $b = $a + 4;
                    }',
            ],
            'concatenation' => [
                'code' => '<?php
                    $a = "Hey " . "Jude,";',
            ],
            'concatenationNonFalsyLiteralStringWithString' => [
                'code' => '<?php
                    function foo(): string {}
                    $a = "Hey " . foo();',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'concatenationWithNumberInWeakMode' => [
                'code' => '<?php
                    $a = "hi" . 5;',
            ],
            'concatenationWithTwoLiteralInt' => [
                'code' => '<?php
                    $a = 7 . 5;',
                'assertions' => [
                    '$a' => 'string',//will contain "75"
                ],
            ],
            'concatenationWithTwoInt' => [
                'code' => '<?php
                    /**
                     * @param positive-int|0 $b
                     * @return numeric-string
                     */
                    function scope(int $a, int $b): string{
                        return $a . $b;
                    }',
            ],
            'concatenateUnion' => [
                'code' => '<?php
                    $arr = ["foobar" => false, "foobaz" => true, "barbaz" => true];
                    $foo = random_int(0, 1) ? "foo" : "bar";
                    $foo .= "baz";
                    $val = $arr[$foo];
                ',
                'assertions' => ['$val' => 'true'],
            ],
            'concatenateLiteralIntAndString' => [
                'code' => '<?php
                    $arr = ["foobar" => false, "foo123" => true];
                    $foo = "foo";
                    $foo .= 123;
                    $val = $arr[$foo];
                ',
                'assertions' => ['$val' => 'true'],
            ],
            'concatenateNonEmptyResultsInNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-lowercase-string $arg */
                    function foobar($arg): string
                    {
                        return $arg;
                    }

                    $foo = rand(0, 1) ? "a" : "b";
                    $bar = rand(0, 1) ? "c" : "d";
                    $baz = $foo . $bar;
                    foobar($baz);
                ',
            ],
            'concatenateEmptyWithNonemptyCast' => [
                'code' => '<?php
                    class A
                    {
                        /** @psalm-return non-empty-lowercase-string */
                        public function __toString(): string
                        {
                            return "foo";
                        }
                    }

                    /** @param non-empty-lowercase-string $arg */
                    function foo($arg): string
                    {
                        return $arg;
                    }

                    $bar = new A();
                    foo("" . $bar);
                ',
            ],
            'concatenateStringableUsesDeclaredStringReturn' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @var lowercase-string $lowercase */
                    $lowercase = "lowercase";
                    $prefixed = "abc" . new Text();
                    $lowercasePrefixed = $lowercase . new Text();',
                'assertions' => [
                    '$prefixed===' => 'non-falsy-string',
                    '$lowercasePrefixed===' => 'string',
                ],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.1',
            ],
            'concatenateNegativeIntLeftSideIsNumeric' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $bar
                     * @return int
                     */
                    function foo(string $bar): int
                    {
                        return (int) $bar;
                    }

                    foo(foo("-123") . 456);
                ',
            ],
            'castToIntPreserveNarrowerIntType' => [
                'code' => '<?php
                    /**
                     * @param positive-int $i
                     * @return positive-int
                     */
                    function takesAnInt(int $i) {
                        /** @psalm-suppress RedundantCast */
                        return (int)$i;
                    }
                ',
            ],
            'concatenateFloatWithInt' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $bar
                     * @return numeric-string
                     */
                    function foo(string $bar): string
                    {
                        return $bar;
                    }

                    foo(-123.456 . 789);
                ',
            ],
            'concatenationWithANumericStringOrAFloatIsNotLowercase' => [
                'code' => '<?php
                    /** @var numeric-string $numeric */
                    $numeric = "1E5";
                    /** @var float $float */
                    $float = 1.0E25;
                    /** @var int $int */
                    $int = 5;
                    /** @var lowercase-string&numeric-string $lowercase_numeric */
                    $lowercase_numeric = "1e5";

                    $prefixed_numeric = "amount_" . $numeric;
                    $suffixed_numeric = $numeric . "_amount";
                    $prefixed_float = "x" . $float;
                    $prefixed_int = "x" . $int;
                    $prefixed_lowercase_numeric = "x" . $lowercase_numeric;
                    $lowered = strtolower($prefixed_numeric);',
                'assertions' => [
                    '$prefixed_numeric===' => 'non-falsy-string',
                    '$suffixed_numeric===' => 'non-falsy-string',
                    '$prefixed_float===' => 'non-falsy-string',
                    '$prefixed_int===' => 'lowercase-string&non-falsy-string',
                    '$prefixed_lowercase_numeric===' => 'lowercase-string&non-falsy-string',
                ],
            ],
            'concatenationOfAUnionKeepsWhatAllItsTypesHave' => [
                'code' => '<?php
                    /**
                     * @param "a"|int $lower
                     * @param "A"|int $upper
                     * @param numeric-string|int $numeric
                     * @param "5 "|int $spaced
                     * @param "a"|false $falsy
                     * @param lowercase-string $suffix
                     * @param int<0, max> $digits
                     */
                    function f(
                        int|string $lower,
                        int|string $upper,
                        int|string $numeric,
                        int|string $spaced,
                        false|string $falsy,
                        string $suffix,
                        int $digits,
                    ): void {
                        $lower_concatenated = $lower . $suffix;
                        /** @psalm-check-type-exact $lower_concatenated = non-empty-lowercase-string */
                        $upper_concatenated = $upper . $suffix;
                        /** @psalm-check-type-exact $upper_concatenated = non-empty-string */
                        $numeric_concatenated = $numeric . $digits;
                        /** @psalm-check-type-exact $numeric_concatenated = non-falsy-string&numeric-string */
                        $spaced_concatenated = $spaced . $digits;
                        /** @psalm-check-type-exact $spaced_concatenated = lowercase-string&non-falsy-string */
                        $falsy_concatenated = $falsy . $suffix;
                        /** @psalm-check-type-exact $falsy_concatenated = string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseOperand'],
                'php_version' => '8.0',
            ],
            'concatenationWithAVariableATryMayLeaveUndefinedIsNotNonFalsy' => [
                'code' => '<?php
                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(string $suffix): void {
                        try {
                            mayThrow();
                            $prefix = "a";
                        } catch (Exception $_) {
                        }

                        $concatenated = $prefix . $suffix;
                        /** @psalm-check-type-exact $concatenated = non-empty-string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
            ],
            'interpolationAndConcatenationGiveTheSameType' => [
                'code' => '<?php
                    /**
                     * @param lowercase-string $lower
                     * @param non-empty-lowercase-string $some_lower
                     * @param numeric-string $numeric
                     * @param int<0, max> $digits
                     * @param literal-string $literal
                     * @param positive-int|non-falsy-string $truthy
                     */
                    function f(
                        int $id,
                        string $any,
                        string $lower,
                        string $some_lower,
                        string $numeric,
                        float $float,
                        int $digits,
                        string $literal,
                        int|string $truthy,
                    ): void {
                        $int_interpolated = "user_$id";
                        $int_concatenated = "user_" . $id;
                        /** @psalm-check-type-exact $int_interpolated = lowercase-string&non-falsy-string */
                        /** @psalm-check-type-exact $int_concatenated = lowercase-string&non-falsy-string */

                        $upper_interpolated = "User_$id";
                        $upper_concatenated = "User_" . $id;
                        /** @psalm-check-type-exact $upper_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $upper_concatenated = non-falsy-string */

                        $any_interpolated = "user_$any";
                        $any_concatenated = "user_" . $any;
                        /** @psalm-check-type-exact $any_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $any_concatenated = non-falsy-string */

                        $lowers_interpolated = "$lower$lower";
                        $lowers_concatenated = $lower . $lower;
                        /** @psalm-check-type-exact $lowers_interpolated = lowercase-string */
                        /** @psalm-check-type-exact $lowers_concatenated = lowercase-string */

                        $zero_interpolated = "0$lower";
                        $zero_concatenated = "0" . $lower;
                        /** @psalm-check-type-exact $zero_interpolated = non-empty-lowercase-string */
                        /** @psalm-check-type-exact $zero_concatenated = non-empty-lowercase-string */

                        $two_interpolated = "$some_lower$some_lower";
                        $two_concatenated = $some_lower . $some_lower;
                        /** @psalm-check-type-exact $two_interpolated = lowercase-string&non-falsy-string */
                        /** @psalm-check-type-exact $two_concatenated = lowercase-string&non-falsy-string */

                        $numeric_interpolated = "x$numeric";
                        $numeric_concatenated = "x" . $numeric;
                        /** @psalm-check-type-exact $numeric_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $numeric_concatenated = non-falsy-string */

                        $float_interpolated = "x$float";
                        $float_concatenated = "x" . $float;
                        /** @psalm-check-type-exact $float_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $float_concatenated = non-falsy-string */

                        $digits_interpolated = "$id$digits";
                        $digits_concatenated = $id . $digits;
                        /** @psalm-check-type-exact $digits_interpolated = lowercase-string&non-falsy-string&numeric-string */
                        /** @psalm-check-type-exact $digits_concatenated = lowercase-string&non-falsy-string&numeric-string */

                        $spaced_interpolated = "5 $digits";
                        $spaced_concatenated = "5 " . $digits;
                        /** @psalm-check-type-exact $spaced_interpolated = lowercase-string&non-falsy-string */
                        /** @psalm-check-type-exact $spaced_concatenated = lowercase-string&non-falsy-string */

                        $literal_interpolated = "x$literal";
                        $literal_concatenated = "x" . $literal;
                        /** @psalm-check-type-exact $literal_interpolated = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $literal_concatenated = literal-string&non-falsy-string */

                        $truthy_interpolated = "$truthy$any";
                        $truthy_concatenated = $truthy . $any;
                        /** @psalm-check-type-exact $truthy_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $truthy_concatenated = non-falsy-string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interpolationAndConcatenationOfAnArrayKeyMayBeAnyString' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @template TArray of array<array-key, array-key>
                     * @param array-key $key
                     * @param T $template
                     * @param key-of<TArray> $key_of
                     * @param value-of<TArray> $value_of
                     * @param int<0, max> $digits
                     */
                    function f(
                        int|string $key,
                        int|string $template,
                        int|string $key_of,
                        int|string $value_of,
                        string $any,
                        int $digits,
                    ): void {
                        $key_prefixed_interpolated = "x$key";
                        $key_prefixed_concatenated = "x" . $key;
                        /** @psalm-check-type-exact $key_prefixed_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $key_prefixed_concatenated = non-falsy-string */

                        $key_suffixed_interpolated = "$key$any";
                        $key_suffixed_concatenated = $key . $any;
                        /** @psalm-check-type-exact $key_suffixed_interpolated = string */
                        /** @psalm-check-type-exact $key_suffixed_concatenated = string */

                        $key_digits_interpolated = "$key$digits";
                        $key_digits_concatenated = $key . $digits;
                        /** @psalm-check-type-exact $key_digits_interpolated = non-empty-string */
                        /** @psalm-check-type-exact $key_digits_concatenated = non-empty-string */

                        $template_prefixed_interpolated = "x$template";
                        $template_prefixed_concatenated = "x" . $template;
                        /** @psalm-check-type-exact $template_prefixed_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $template_prefixed_concatenated = non-falsy-string */

                        $template_suffixed_interpolated = "$template$any";
                        $template_suffixed_concatenated = $template . $any;
                        /** @psalm-check-type-exact $template_suffixed_interpolated = string */
                        /** @psalm-check-type-exact $template_suffixed_concatenated = string */

                        $template_digits_interpolated = "$template$digits";
                        $template_digits_concatenated = $template . $digits;
                        /** @psalm-check-type-exact $template_digits_interpolated = non-empty-string */
                        /** @psalm-check-type-exact $template_digits_concatenated = non-empty-string */

                        $key_of_prefixed_interpolated = "x$key_of";
                        $key_of_prefixed_concatenated = "x" . $key_of;
                        /** @psalm-check-type-exact $key_of_prefixed_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $key_of_prefixed_concatenated = non-falsy-string */

                        $key_of_suffixed_interpolated = "$key_of$any";
                        $key_of_suffixed_concatenated = $key_of . $any;
                        /** @psalm-check-type-exact $key_of_suffixed_interpolated = string */
                        /** @psalm-check-type-exact $key_of_suffixed_concatenated = string */

                        $value_of_prefixed_interpolated = "x$value_of";
                        $value_of_prefixed_concatenated = "x" . $value_of;
                        /** @psalm-check-type-exact $value_of_prefixed_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $value_of_prefixed_concatenated = non-falsy-string */

                        $value_of_suffixed_interpolated = "$value_of$any";
                        $value_of_suffixed_concatenated = $value_of . $any;
                        /** @psalm-check-type-exact $value_of_suffixed_interpolated = string */
                        /** @psalm-check-type-exact $value_of_suffixed_concatenated = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interpolationAndConcatenationOfAnObjectConvertingToAFalsyString' => [
                'code' => '<?php
                    final class Zero {
                        /** @return numeric-string */
                        public function __toString(): string {
                            return "0";
                        }
                    }

                    final class Name {
                        /** @return non-falsy-string */
                        public function __toString(): string {
                            return "name";
                        }
                    }

                    function f(Zero $zero, Name $name, string $any): void {
                        $zero_interpolated = "$zero$any";
                        $zero_concatenated = $zero . $any;
                        /** @psalm-check-type-exact $zero_interpolated = non-empty-string */
                        /** @psalm-check-type-exact $zero_concatenated = non-empty-string */

                        $name_interpolated = "$name$any";
                        $name_concatenated = $name . $any;
                        /** @psalm-check-type-exact $name_interpolated = non-falsy-string */
                        /** @psalm-check-type-exact $name_concatenated = non-falsy-string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
            ],
            'interpolationOfManyLiteralDigitsIsALiteral' => [
                'code' => '<?php
                    /**
                     * @param int<0, 9> $a
                     * @param int<0, 9> $b
                     */
                    function f(int $a, int $b): void {
                        $digits = "$a$b";
                        /** @psalm-check-type-exact $digits = literal-string&non-falsy-string */
                    }',
            ],
            'interpolationWithAnIntIsALowercaseString' => [
                'code' => '<?php
                    /** @param lowercase-string $s */
                    function takesLower(string $s): void {
                        echo $s;
                    }

                    function f(int $id): void {
                        takesLower("user_$id");
                    }',
            ],
            'concatenateIntIsLowercase' => [
                'code' => '<?php
                    /**
                     * @param non-empty-lowercase-string $bar
                     * @return non-empty-lowercase-string
                     */
                    function foobar(string $bar): string
                    {
                        return $bar;
                    }

                    /** @var lowercase-string */
                    $foo = "abc";
                    /** @var int */
                    $bar = 123;
                    foobar($foo . $bar);
                ',
            ],
            'concatenateNonFalsyStringWithUndefinedConstant' => [
                'code' => '<?php
                    /**
                     * @param non-falsy-string $arg
                     * @return non-falsy-string
                     */
                    function foo( $arg ) {
                        /** @psalm-suppress UndefinedConstant */
                        return FOO . $arg;
                    }
                ',
            ],
            'concatenateNonEmptyStringWithUndefinedConstant' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $arg
                     * @return non-empty-string
                     */
                    function foo( $arg ) {
                        /** @psalm-suppress UndefinedConstant */
                        return FOO . $arg;
                    }
                ',
            ],
            'possiblyInvalidAdditionOnBothSides' => [
                'code' => '<?php
                    function foo(string $s) : int {
                        return strpos($s, "a") + strpos($s, "b");
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseOperand'],
            ],
            'bitwiseoperations' => [
                'code' => '<?php
                    $a = 4 & 5;
                    $b = 2 | 3;
                    $c = 4 ^ 3;
                    $d = 1 << 2;
                    $e = 15 >> 2;
                    $f = "a" & "b";',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'int',
                    '$d' => 'int',
                    '$e' => 'int',
                    '$f' => 'string',
                ],
            ],
            'ComplexLiteralBitwise' => [
                'code' => '<?php
                    /**
                     * @return 7
                     */
                    function scope(){
                        return 1 | 2 | 4 | (1 & 0);
                    }',
            ],
            'bitwiseOperationsOfMasksInALoopStayMasks' => [
                'code' => '<?php
                    final class Flags {
                        public const A = 1;
                        public const B = 2;
                        public const C = 4;
                        public const D = 8;
                    }

                    /**
                     * @param list<int-mask-of<Flags::*>> $masks
                     * @return int-mask-of<Flags::*>
                     */
                    function combine(array $masks): int {
                        $combined = 0;
                        foreach ($masks as $mask) {
                            if ($mask === 0) {
                                $combined |= Flags::A | Flags::B;
                                continue;
                            }

                            $combined |= $mask;
                            $combined &= Flags::A | Flags::C | Flags::D;
                            $combined ^= Flags::B;
                        }

                        return $combined;
                    }',
            ],
            'bitwiseOrOfAFlagPerIterationReachesEveryCombination' => [
                'code' => <<<'PHP'
                    <?php
                    final class Types {
                        private const STRING = 1;
                        private const INT = 2;
                        private const NULL = 64;
                        private const ANY = self::STRING | self::INT | self::NULL;

                        /** @param array<string> $subs */
                        public function has(array $subs): bool {
                            $types = 0;

                            foreach ($subs as $item) {
                                if ($item === "null") {
                                    $types |= self::NULL;
                                } else {
                                    $types |= match ($item) {
                                        "string" => self::STRING,
                                        "integer" => self::INT,
                                    };
                                }
                            }

                            /** @psalm-check-type-exact $types = 0|1|2|3|64|65|66|67 */;
                            return ($types & self::ANY) === self::ANY;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'bitwiseOrWithoutACompoundAssignmentReachesEveryCombination' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $flags = 0;
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $flags = $flags | 1;
                            } elseif (rand(0, 1)) {
                                $flags = $flags | 2;
                            } elseif (rand(0, 1)) {
                                $flags = $flags | 4;
                            } else {
                                $flags = $flags | 8;
                            }
                        }
                        /** @psalm-check-type-exact $flags = 0|1|2|3|4|5|6|7|8|9|10|11|12|13|14|15 */;
                    }
                    PHP,
            ],
            'bitwiseXorOfAFlagPerIterationReachesEveryCombination' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $flags = 0;
                        do {
                            if (rand(0, 1)) {
                                $flags ^= 1;
                            } elseif (rand(0, 1)) {
                                $flags ^= 2;
                            } else {
                                $flags ^= 4;
                            }
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $flags = 0|1|2|3|4|5|6|7 */;
                    }
                    PHP,
            ],
            'bitwiseOrIntoAPropertyAndAnOffsetReachesEveryCombination' => [
                'code' => <<<'PHP'
                    <?php
                    final class Holder {
                        public int $flags = 0;

                        public function f(): void {
                            $this->flags = 0;
                            $shape = ["flags" => 0];
                            for (; rand(0, 1);) {
                                if (rand(0, 1)) {
                                    $this->flags |= 1;
                                    $shape["flags"] |= 1;
                                } elseif (rand(0, 1)) {
                                    $this->flags |= 2;
                                    $shape["flags"] |= 2;
                                } else {
                                    $this->flags |= 4;
                                    $shape["flags"] |= 4;
                                }
                            }
                            /** @psalm-check-type-exact $this->flags = 0|1|2|3|4|5|6|7 */;
                            /** @psalm-check-type-exact $shape = array{flags: 0|1|2|3|4|5|6|7} */;
                        }
                    }
                    PHP,
            ],
            'bitwiseOrOfMoreFlagsThanTheLiteralsKeptGivesAnInt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $flags = 0;
                        while (rand(0, 1)) {
                            $flags |= match (rand(0, 9)) {
                                0 => 1,
                                1 => 2,
                                2 => 4,
                                3 => 8,
                                4 => 16,
                                5 => 32,
                                6 => 64,
                                7 => 128,
                                8 => 256,
                                default => 512,
                            };
                        }
                        /** @psalm-check-type-exact $flags = int */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonWithAKnownResultIsTrueOrFalse' => [
                'code' => '<?php
                    /**
                     * @param 1 $one
                     * @param \'1\' $string
                     * @return true
                     */
                    function loose(int $one, string $string): bool
                    {
                        return $one == $string;
                    }

                    /** @return false */
                    function looseLiterals(): bool
                    {
                        return "a" == 5;
                    }

                    /** @return true */
                    function strict(): bool
                    {
                        return "a" === "a";
                    }',
            ],
            'everyComparisonOfLiteralsIsEvaluated' => [
                'code' => '<?php
                    $equal = "1e3" == "1000";
                    $notEqual = 1 != 1.0;
                    $identical = 1 === 1.0;
                    $notIdentical = 1 !== "1";
                    $greater = 2 > 10;
                    $greaterOrEqual = "b" >= "a";
                    $smaller = "2" < "10";
                    $smallerOrEqual = 1.5 <= 1;
                    $null = null == false;
                    $bool = true === false;
                    $negated = !(1 === 1);',
                'assertions' => [
                    '$equal===' => 'true',
                    '$notEqual===' => 'false',
                    '$identical===' => 'false',
                    '$notIdentical===' => 'true',
                    '$greater===' => 'false',
                    '$greaterOrEqual===' => 'true',
                    '$smaller===' => 'true',
                    '$smallerOrEqual===' => 'false',
                    '$null===' => 'true',
                    '$bool===' => 'false',
                    '$negated===' => 'false',
                ],
                'ignored_issues' => ['TypeDoesNotContainType', 'RedundantCondition'],
            ],
            'comparisonOfUnionsOfLiteralsIsKnownWhenEveryPairGivesTheSameResult' => [
                'code' => '<?php
                    /** @var 1|2 */
                    $low = $GLOBALS["low"];
                    /** @var 2|3 */
                    $middle = $GLOBALS["middle"];
                    /** @var 5|"6" */
                    $high = $GLOBALS["high"];

                    $smaller = $low < $high;
                    $identical = $low === $high;
                    $overlap = $low === $middle;
                    $mayBeSmaller = $low < $middle;',
                'assertions' => [
                    '$smaller===' => 'true',
                    '$identical===' => 'false',
                    '$overlap===' => 'bool',
                    '$mayBeSmaller===' => 'bool',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'comparisonOfANumberAndAStringBeforePhp8' => [
                'code' => '<?php
                    $zero = "a" == 0;
                    $prefix = "5 apples" == 5;
                    $float = 1.5 == "1.5kg";
                    $negative = "a" > -1;
                    $strict = "a" === 0;
                    $trailingSpace = "1 " == "1";
                    $trailingFormFeed = "1\f" == "1";
                    $roundedFloat = 9007199254740993 == "9007199254740992.0";
                    $exactInt = 9007199254740993 == "9007199254740992 apples";
                    $bigFloat = 0 < "1e30";
                    $exponentWithoutDigits = "5eggs" == 5;',
                'assertions' => [
                    '$trailingFormFeed===' => 'bool',
                    '$roundedFloat===' => 'true',
                    '$exactInt===' => 'false',
                    '$bigFloat===' => 'true',
                    '$exponentWithoutDigits===' => 'true',
                    '$zero===' => 'true',
                    '$prefix===' => 'true',
                    '$float===' => 'true',
                    '$negative===' => 'true',
                    '$strict===' => 'false',
                    '$trailingSpace===' => 'bool',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '7.4',
            ],
            'comparisonOfANumberAndAStringSincePhp8' => [
                'code' => '<?php
                    $zero = "a" == 0;
                    $prefix = "5 apples" == 5;
                    $trailingSpace = "1 " == "1";',
                'assertions' => [
                    '$zero===' => 'false',
                    '$prefix===' => 'false',
                    '$trailingSpace===' => 'true',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'comparisonOfConstantsInAConstantExpression' => [
                'code' => '<?php
                    final class Settings {
                        public const LEVEL = 3;
                        public const IS_VERBOSE = self::LEVEL > 2;
                        public const IS_QUIET = self::LEVEL < 1;
                    }

                    $verbose = Settings::IS_VERBOSE;
                    $quiet = Settings::IS_QUIET;',
                'assertions' => [
                    '$verbose===' => 'true',
                    '$quiet===' => 'false',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'comparisonOfConstantsOfAnotherClassInAConstantExpression' => [
                'code' => '<?php
                    final class Levels {
                        public const CURRENT = 3;
                        public const NAME = "a";
                    }

                    final class Settings {
                        public const IS_VERBOSE = Levels::CURRENT > 2;
                        public const IS_QUIET = Levels::CURRENT <= 2;
                        public const IS_A = Levels::NAME === "a";
                        public const CHAINED = self::IS_VERBOSE === true;
                    }

                    final class Late {
                        public const IS_HIGH = Behind::LEVEL >= 10;
                    }

                    final class Behind {
                        public const LEVEL = 10;
                    }

                    $verbose = Settings::IS_VERBOSE;
                    $quiet = Settings::IS_QUIET;
                    $is_a = Settings::IS_A;
                    $chained = Settings::CHAINED;
                    $high = Late::IS_HIGH;',
                'assertions' => [
                    '$verbose===' => 'true',
                    '$quiet===' => 'false',
                    '$is_a===' => 'true',
                    '$chained===' => 'true',
                    '$high===' => 'true',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'comparisonOfABuiltinConstantOfAnotherClassInAConstantExpression' => [
                'code' => '<?php
                    abstract class Levels {
                        public const CURRENT = PHP_INT_SIZE;
                        public const LIMIT = 4;
                    }

                    final class Settings {
                        public const IS_VERBOSE = Levels::CURRENT > 6;
                        public const IS_BIG = Levels::LIMIT > 2;
                    }

                    $verbose = Settings::IS_VERBOSE;
                    $big = Settings::IS_BIG;',
                'assertions' => [
                    '$verbose===' => 'bool',
                    '$big===' => 'true',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'comparisonOfAConstantOfSeveralValuesIsABool' => [
                'code' => '<?php
                    final class Sizes {
                        public const SIZE = PHP_INT_SIZE;
                        public const IS_64 = PHP_INT_SIZE === 8;
                        public const SAME = self::SIZE === 8;
                        public const WIN = PHP_OS_FAMILY === "Windows";
                        public const LABEL = "x" . PHP_INT_SIZE;
                    }

                    final class Other {
                        public const VIA = Sizes::SIZE === 8;
                    }

                    $is_64 = Sizes::IS_64;
                    $same = Sizes::SAME;
                    $win = Sizes::WIN;
                    $via = Other::VIA;
                    $label = Sizes::LABEL;',
                'assertions' => [
                    '$is_64===' => 'bool',
                    '$same===' => 'bool',
                    '$win===' => 'bool',
                    '$via===' => 'bool',
                    '$label===' => "'x4'|'x8'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionOfAComparisonOfAConstantOfSeveralValuesIsNotRedundant' => [
                'code' => '<?php
                    final class Sizes {
                        public const IS_64 = PHP_INT_SIZE === 8;
                    }

                    function bits(): int {
                        if (Sizes::IS_64) {
                            return 64;
                        }

                        return 32;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'comparisonOfAStringConstantOfAnotherClassBeforePhp8' => [
                'code' => '<?php
                    final class Levels {
                        public const NAME = "a";
                    }

                    final class Settings {
                        public const IS_ZERO = Levels::NAME == 0;
                    }

                    $is_zero = Settings::IS_ZERO;',
                'assertions' => [
                    '$is_zero===' => 'true',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'comparisonOfAStringConstantOfAnotherClassSincePhp8' => [
                'code' => '<?php
                    final class Levels {
                        public const NAME = "a";
                    }

                    final class Settings {
                        public const IS_ZERO = Levels::NAME == 0;
                    }

                    $is_zero = Settings::IS_ZERO;',
                'assertions' => [
                    '$is_zero===' => 'false',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'comparisonOfAValueThatIsNotAlwaysTheLiteralIsABool' => [
                'code' => '<?php
                    class Base {
                        public const NAME = "base";

                        public static function isBase(): bool
                        {
                            $is_base = static::NAME === "base";
                            /** @psalm-check-type-exact $is_base = bool */;

                            $is_class = static::class === self::class;
                            /** @psalm-check-type-exact $is_class = bool */;

                            // class names are written in any case: "base" is not "Base"
                            $is_same_case = base::class === Base::class;
                            /** @psalm-check-type-exact $is_same_case = bool */;

                            return $is_base && $is_class && $is_same_case;
                        }
                    }

                    function counter(): bool
                    {
                        /** @var int */
                        static $calls = 0;
                        $is_first = $calls === 0;
                        /** @psalm-check-type-exact $is_first = bool */;
                        $calls++;

                        return $is_first;
                    }

                    $windows = DIRECTORY_SEPARATOR === "\\\\";
                    $int64 = PHP_INT_SIZE === 8;
                    // PHP 8.5 warns when NAN is converted to a bool
                    $nan = NAN == true;',
                'assertions' => [
                    '$windows===' => 'bool',
                    '$int64===' => 'bool',
                    '$nan===' => 'bool',
                ],
                'ignored_issues' => ['InvalidClass'],
            ],
            'comparisonOfAValueWhoseTypeIsStillInferredIsABool' => [
                'code' => '<?php
                    $list = new ArrayObject([1]);
                    $is_one = $list[0] === 1;',
                'assertions' => [
                    '$is_one===' => 'bool',
                ],
            ],
            'comparisonOfAVariableALoopChangesIsABool' => [
                'code' => '<?php
                    /** @param list<string> $items */
                    function join_items(array $items): string
                    {
                        $result = "";
                        $i = 0;
                        $started = false;

                        foreach ($items as $item) {
                            $is_first = $i === 0;
                            $has_started = $started === true;

                            if (!$is_first) {
                                $result .= ", ";
                            }

                            if ($has_started) {
                                $result .= " ";
                            }

                            $result .= $item;
                            $started = true;
                            $i++;
                        }

                        return $result;
                    }',
            ],
            'comparisonOfConstantsInACondition' => [
                'code' => '<?php
                    final class Settings {
                        public const LEVEL = 3;
                    }

                    function chosen(int $i): string
                    {
                        $separator = ",";

                        return Settings::LEVEL > 2 ? "a" . $i : $separator;
                    }

                    function matched(int $i): string
                    {
                        return match (true) {
                            Settings::LEVEL < 2 => "quiet",
                            $i > 2 => "loud",
                            default => "normal",
                        };
                    }

                    function matchedFalse(): string
                    {
                        return match (false) {
                            Settings::LEVEL > 2 => "quiet",
                            default => "loud",
                        };
                    }

                    function switched(): string
                    {
                        switch (Settings::LEVEL > 2) {
                            case true:
                                return "loud";
                            default:
                                return "quiet";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'comparisonOfAVariableThatMayBeUndefinedIsABool' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $one = 1;
                    }

                    $is_one = $one === 1;

                    try {
                        echo intdiv(1, rand(0, 1));
                        $two = 2;
                    } catch (ArithmeticError $_) {
                    }

                    $is_two = $two === 2;',
                'assertions' => [
                    '$is_one===' => 'bool',
                    '$is_two===' => 'bool',
                ],
                'ignored_issues' => ['PossiblyUndefinedGlobalVariable'],
            ],
            'comparisonOfMoreLiteralsThanTheLimitIsABool' => [
                'code' => '<?php
                    /** @var ' . implode('|', range(1, 30)) . ' */
                    $low = $GLOBALS["low"];
                    /** @var ' . implode('|', range(31, 60)) . ' */
                    $high = $GLOBALS["high"];

                    $smaller = $low < $high;',
                'assertions' => [
                    '$smaller===' => 'bool',
                ],
            ],
            'comparisonOfConstantsInALogicalOperand' => [
                'code' => '<?php
                    final class Settings {
                        public const LEVEL = 3;
                    }

                    function f(bool $b): bool
                    {
                        if (Settings::LEVEL === 3) {
                            return $b;
                        }

                        return $b && Settings::LEVEL > 2;
                    }

                    function g(bool $b): bool
                    {
                        return !(Settings::LEVEL < 2) && $b;
                    }

                    function h(bool $b): bool
                    {
                        return Settings::LEVEL < 2 || $b;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'booleanXor' => [
                'code' => '<?php
                    $a = 4 ^ 1;
                    $b = 3 ^ 1;
                    $c = (true xor false);
                    $d = (false xor false);',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'bool',
                    '$d' => 'bool',
                ],
            ],
            'xorOfOperandsOfAnyTypeIsABool' => [
                'code' => '<?php
                    function takesBool(bool $b): void {}

                    function f(?string $email, ?string $phone, int $a, object $o): void {
                        takesBool($email xor $phone);
                        takesBool($a % 2 xor $o);
                    }

                    $s = rand(0, 1) ? "a" : null;
                    $i = rand(0, 5);
                    $one = ($s xor $i);
                    $list = [($i xor 2)];',
                'assertions' => [
                    '$one===' => 'bool',
                    '$list===' => 'list{bool}',
                ],
            ],
            'ternaryAssignment' => [
                'code' => '<?php
                    rand(0, 1) ? $a = 1 : $a = 2;
                    echo $a;',
            ],
            'assignmentInRHS' => [
                'code' => '<?php
                    $name = rand(0, 1) ? "hello" : null;
                    if ($name !== null || ($name = rand(0, 1) ? "hello" : null) !== null) {}',
            ],
            'floatIncrement' => [
                'code' => '<?php
                    $a = 1.1;
                    $a++;
                    $b = 1.1;
                    $b += 1;',
                'assertions' => [
                    '$a' => 'float',
                    '$b' => 'float',
                ],
            ],
            'incrementOfTheItemsOfAnArrayThatStartsEmptyCountsFromOne' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function countKeys(array $keys): int {
                        $counts = [];
                        foreach ($keys as $key) {
                            if ($key !== "") {
                                $counts[$key]++;
                            }
                        }
                        /** @psalm-check-type-exact $counts = array<non-empty-string, int<1, max>> */;
                        return count($counts);
                    }

                    /** @param list<string> $keys */
                    function addAndSubtract(array $keys): void {
                        $added = [];
                        $added_string = [];
                        $subtracted = [];
                        foreach ($keys as $key) {
                            $added[$key] += 1;
                            $added_string[$key] += "2";
                            $subtracted[$key] -= 1;
                        }
                        /** @psalm-check-type-exact $added = array<string, int<1, max>> */;
                        /** @psalm-check-type-exact $added_string = array<string, int<2, max>> */;
                        /** @psalm-check-type-exact $subtracted = array<string, int<min, -1>> */;
                    }',
            ],
            'decrementOfTheItemsOfAnArrayThatStartsEmptyLeavesTheirNull' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function decrement(array $keys): void {
                        $down = [];
                        foreach ($keys as $key) {
                            $down[$key]--;
                        }
                        /** @psalm-check-type-exact $down = array<string, null> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['NullOperand'],
            ],
            'guardedDecrementOfAnItemOfAnArrayThatStartsEmptyLeavesNoNull' => [
                'code' => '<?php
                    /**
                     * @param list<string> $keys
                     * @return array<string, int>
                     */
                    function notEmpty(array $keys): array {
                        $e = [];
                        foreach ($keys as $key) {
                            if (!empty($e[$key])) {
                                $e[$key]--;
                            } else {
                                $e[$key] = 10;
                            }
                        }
                        return $e;
                    }

                    /**
                     * @param list<string> $keys
                     * @return array<string, int>
                     */
                    function positive(array $keys): array {
                        $e = [];
                        foreach ($keys as $key) {
                            if (($e[$key] ?? 0) > 0) {
                                $e[$key]--;
                            } else {
                                $e[$key] = 10;
                            }
                        }
                        return $e;
                    }

                    /** @param list<string> $keys */
                    function incremented(array $keys): void {
                        $e = [];
                        foreach ($keys as $key) {
                            if (!empty($e[$key])) {
                                $e[$key]++;
                            } else {
                                $e[$key] = 5;
                            }
                        }
                        /** @psalm-check-type-exact $e = array<string, int<5, max>> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'compoundAssignmentOfMissingItemsOfArraysThatStartEmpty' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): void {
                        $sums = [];
                        $other = [];
                        $products = [];
                        foreach ($keys as $key) {
                            $sums[$key] += $other[$key];
                            $products[$key] *= 3;
                        }
                        /** @psalm-check-type-exact $sums = array<string, 0> */;
                        /** @psalm-check-type-exact $products = array<string, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['EmptyArrayAccess'],
            ],
            'intArithmeticAssignmentAdditionFromFunction' => [
                'code' => '<?php
                    function intFunc(): int {
                        return 5;
                    }
                    $a = 1;
                    $a += intFunc();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'intArithmeticAssignmentAddition' => [
                'code' => '<?php
                    $a = 1;
                    $a += 5;',
                'assertions' => [
                    '$a===' => '6',
                ],
            ],
            'intArithmeticAssignmentSubtractionFromFunction' => [
                'code' => '<?php
                    function intFunc(): int {
                        return 5;
                    }
                    $a = 8;
                    $a -= intFunc();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'intArithmeticAssignmentSubtraction' => [
                'code' => '<?php
                    $a = 8;
                    $a -= 5;',
                'assertions' => [
                    '$a===' => '3',
                ],
            ],
            'exponent' => [
                'code' => '<?php
                    $b = 4 ** 5;',
                'assertions' => [
                    '$b' => 'int',
                ],
            ],
            'bitwiseOperationsOfFloatsOfUnknownValueAreNotReported' => [
                'code' => <<<'PHP'
                    <?php
                    function colors(int $r, int $g, int $b, string $octal, float $x): int {
                        $a = round($b / 255) << 2 | (round($g / 255) << 1) | round($r / 255);
                        $f = floor($r / 2) & 1;
                        $o = octdec($octal) | 2;
                        $h = hexdec('ff') & 255;
                        $l = $x | 1;
                        $m = ~$x;
                        $p = $x % 2;

                        return $a + $f + $o + $h + $l + $m + $p;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'bitwiseOperationOfValuesThatMayBeIntsOrStringsMayGiveEither' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return int|string */
                    function intOrString() {
                        return rand(0, 1) ? 6 : "3";
                    }

                    /** @return array-key */
                    function arrayKey() {
                        return rand(0, 1) ? 6 : "3";
                    }

                    $a = intOrString();
                    $b = intOrString();
                    $and = $a & $b;
                    $or = $a | $b;
                    $xor = $a ^ $b;
                    $keys = arrayKey() & arrayKey();
                    $assigned = intOrString();
                    $assigned |= intOrString();
                    $strings = (string) $a & (string) $b;
                    $with_string_on_the_right = $a ^ (string) $b;
                    $with_string_on_the_left = (string) $a & $b;

                    /** @return numeric-string|int */
                    function numericStringOrInt() {
                        return rand(0, 1) ? 6 : "3";
                    }

                    /** @return int|numeric-string */
                    function intOrNumericString() {
                        return rand(0, 1) ? 6 : "3";
                    }

                    $numeric_strings_first = numericStringOrInt() & numericStringOrInt();
                    $ints_first = intOrNumericString() & intOrNumericString();
                    PHP,
                'assertions' => [
                    '$and===' => 'int|string',
                    '$or===' => 'int|string',
                    '$xor===' => 'int|string',
                    '$keys===' => 'int|string',
                    '$assigned===' => 'int|string',
                    '$strings===' => 'string',
                    '$with_string_on_the_right===' => 'int|string',
                    '$with_string_on_the_left===' => 'int|string',
                    '$numeric_strings_first===' => 'int|string',
                    '$ints_first===' => 'int|string',
                ],
                'ignored_issues' => ['PossiblyInvalidOperand'],
            ],
            'postIncrementOfAnIntCastToAStringIsThatString' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $i): string {
                        $s = (string) $i;
                        return $s++;
                    }
                    PHP,
            ],
            'bitwiseOperationOnStringsOfAnyKindGivesAString' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param non-decimal-int-string $a
                     * @param non-decimal-int-string $b
                     * @param interface-string $i
                     * @param enum-string $e
                     * @return list<string>
                     */
                    function f(int $id, string $mask, string $a, string $b, string $i, string $e): array {
                        return [(string) $id | $mask, $a | $b, $i ^ $mask, $e & $mask];
                    }
                    PHP,
            ],
            'bitwiseOperationOnTemplatesBoundByAStringGivesAString' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string
                     * @param T|'x' $t
                     */
                    function unionWithALiteral(string $t, string $s): string {
                        return $t & $s;
                    }

                    /**
                     * @template T of string
                     * @param T $t
                     */
                    function template(string $t, string $s): string {
                        return $t | $s;
                    }
                    PHP,
            ],
            'bitwiseOperationOnATemplateBoundByAStringTemplateGivesAString' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of string
                     * @template U of T
                     * @param U $u
                     */
                    function f(string $u, string $s): string {
                        return $u & $s;
                    }
                    PHP,
            ],
            'bitwiseOperationOfAFloatAndAStringThatMayBeNumericMayGiveAnInt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var float|string $a */
                    $a = 1.0;
                    /** @var string $s */
                    $s = "3";

                    $r = $a & $s;
                    PHP,
                'assertions' => [
                    '$r===' => 'int|string',
                ],
                'ignored_issues' => ['PossiblyInvalidOperand'],
            ],
            'incrementOfANonDecimalIntStringIsAStringIncrement' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return non-decimal-int-string */
                    function column() {
                        return "A";
                    }

                    $a = column();
                    $a++;
                    PHP,
                'assertions' => [
                    '$a===' => 'non-empty-string',
                ],
                'ignored_issues' => ['StringIncrement'],
            ],
            'bitwiseOperationsOfNonNumbersGiveIntsOrStrings' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<int|string, mixed> $log */
                    $log = [];
                    /** @var string $numeric */
                    $numeric = "12";
                    /** @var string $other */
                    $other = "ab";
                    /** @var bool $flag */
                    $flag = true;

                    $levels = 0;
                    foreach ($log as $type => $_) {
                        $levels |= $type;
                    }

                    $all = true;
                    foreach ($log as $item) {
                        $all &= empty($item);
                    }

                    $or = 1 | $numeric;
                    $shifted = 5 << $numeric;
                    $strings = $numeric ^ $other;
                    $bool = $flag | 1;
                    PHP,
                'assertions' => [
                    '$levels===' => 'int',
                    '$all===' => 'int|true',
                    '$or===' => 'int',
                    '$shifted===' => 'int',
                    '$strings===' => 'string',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand', 'InvalidOperand'],
                'php_version' => '8.3',
            ],
            'moduloOfAStringOrABoolIsAnInt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $digits */
                    $digits = "12";
                    /** @var bool $flag */
                    $flag = true;
                    /** @var int $int */
                    $int = 5;
                    /** @var string|int $either */
                    $either = 5;

                    $string = $digits % 97;
                    $bool = $flag % 2;
                    $divisor = $int % $flag;
                    $union = $either % 3;
                    $concatenated = ($int . $digits) % 97;
                    PHP,
                'assertions' => [
                    '$string===' => 'int<-96, 96>',
                    '$bool===' => 'int<-1, 1>',
                    '$divisor===' => 'int',
                    '$union===' => 'int<-2, 2>',
                    '$concatenated===' => 'int<-96, 96>',
                ],
                'ignored_issues' => ['InvalidOperand', 'PossiblyInvalidOperand'],
                'php_version' => '8.3',
            ],
            'arithmeticOnABoolIsAsOnAnInt' => [
                'code' => '<?php
                    function compare(bool $a, bool $b): int {
                        return $a - $b;
                    }

                    /** @param list<bool> $flags */
                    function countSet(array $flags): int {
                        $count = 0;
                        foreach ($flags as $flag) {
                            $count += $flag;
                        }
                        return $count;
                    }

                    function f(bool $flag, int $i, float $f, string $s, ?bool $nullable): void {
                        $product = $i * $flag;
                        /** @psalm-check-type-exact $product = int */;
                        $true = true + 1;
                        /** @psalm-check-type-exact $true = int */;
                        $with_nullable = $nullable + $i;
                        /** @psalm-check-type-exact $with_nullable = int */;
                        $float = $flag + $f;
                        /** @psalm-check-type-exact $float = float */;
                        $quotient = $i / $flag;
                        /** @psalm-check-type-exact $quotient = float|int */;
                        $power = $flag ** $i;
                        /** @psalm-check-type-exact $power = float|int */;
                        $with_string = $flag + $s;
                        /** @psalm-check-type-exact $with_string = float|int */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'PossiblyNullOperand'],
            ],
            'arithmeticOnAUnionCountsItsBool' => [
                'code' => '<?php
                    /**
                     * @param bool|float $bool_or_float
                     * @param bool|int $bool_or_int
                     * @param int|numeric-string $number
                     */
                    function f($bool_or_float, $bool_or_int, $number, bool $flag, int $i): void {
                        $sum = $bool_or_float + $i;
                        /** @psalm-check-type-exact $sum = float|int */;
                        $product = $bool_or_int * $bool_or_int;
                        /** @psalm-check-type-exact $product = int */;
                        $with_number = $flag + $number;
                        /** @psalm-check-type-exact $with_number = float|int */;
                    }

                    /** @param 2|true $literal */
                    function literal($literal): int {
                        $sum = $literal + 3;
                        /** @psalm-check-type-exact $sum = int */;
                        return $sum;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'PossiblyInvalidOperand'],
            ],
            'falseAndNullWithABoolGiveAnInt' => [
                'code' => '<?php
                    /** @param float|false $float_or_false */
                    function f($float_or_false, ?float $nullable, bool $flag): void {
                        $sum = $float_or_false + $flag;
                        /** @psalm-check-type-exact $sum = float|int */;
                        $difference = $flag - $nullable;
                        /** @psalm-check-type-exact $difference = float|int */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'PossiblyInvalidOperand', 'PossiblyFalseOperand', 'PossiblyNullOperand'],
            ],
            'falseAndNullWithAnIntGiveAnInt' => [
                'code' => '<?php
                    /** @param float|false $float_or_false */
                    function f($float_or_false, ?float $nullable, int $i, bool $flag): void {
                        $sum = $float_or_false + $i;
                        /** @psalm-check-type-exact $sum = float|int */;
                        $difference = $nullable - $i;
                        /** @psalm-check-type-exact $difference = float|int */;
                        $one_or_six = ($flag ? null : 5) + 1;
                        /** @psalm-check-type-exact $one_or_six = 1|6 */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'PossiblyFalseOperand', 'PossiblyNullOperand'],
            ],
            'ignoredFalseOrNullOfAReturnTypeAddsNoZero' => [
                'code' => '<?php
                    /**
                     * @return positive-int|false
                     * @psalm-ignore-falsable-return
                     */
                    function size() { return rand(0, 1) ? 5 : false; }

                    /**
                     * @return positive-int|null
                     * @psalm-ignore-nullable-return
                     */
                    function sizeOrNull() { return rand(0, 1) ? 5 : null; }

                    $double = size() * 2;
                    /** @psalm-check-type-exact $double = int<2, max> */;
                    $double_or_null = sizeOrNull() * 2;
                    /** @psalm-check-type-exact $double_or_null = int<2, max> */;',
            ],
            'ignoredFalseOrNullOfAReturnTypeAddedToAFalseOrANullIsNotKept' => [
                'code' => '<?php
                    /**
                     * @return positive-int|false
                     * @psalm-ignore-falsable-return
                     */
                    function size() { return rand(0, 1) ? 5 : false; }

                    /**
                     * @return positive-int|null
                     * @psalm-ignore-nullable-return
                     */
                    function sizeOrNull() { return rand(0, 1) ? 5 : null; }

                    /**
                     * @param int|false $f
                     */
                    function f(?int $n, $f): void {
                        /** @psalm-suppress PossiblyNullOperand */
                        $sum = sizeOrNull() + $n;
                        /** @psalm-check-type-exact $sum = int */;
                        /** @psalm-suppress PossiblyNullOperand */
                        $difference = sizeOrNull() - $n;
                        /** @psalm-check-type-exact $difference = int */;
                        /** @psalm-suppress PossiblyNullOperand */
                        $reversed = $n + sizeOrNull();
                        /** @psalm-check-type-exact $reversed = int */;
                        /** @psalm-suppress PossiblyFalseOperand */
                        $false_sum = size() + $f;
                        /** @psalm-check-type-exact $false_sum = int */;
                    }',
            ],
            'nullAddedInALoopKeepsTheBoundOfTheAccumulator' => [
                'code' => '<?php
                    /** @return int<0, max>|null */
                    function size(string $s): ?int { return $s === "" ? null : strlen($s); }

                    /**
                     * @param list<string> $names
                     * @return int<0, max>
                     */
                    function total(array $names): int {
                        $total = 0;
                        foreach ($names as $name) {
                            /** @psalm-suppress PossiblyNullOperand */
                            $total += size($name);
                        }
                        return $total;
                    }',
            ],
            'nullMultipliedInALoopKeepsTheBoundOfTheProduct' => [
                'code' => '<?php
                    /**
                     * @param int<1, max>|null $n
                     * @return int<0, max>
                     */
                    function product(array $xs, ?int $n): int {
                        $p = 1;
                        foreach ($xs as $_) {
                            /** @psalm-suppress PossiblyNullOperand */
                            $p *= $n;
                        }
                        /** @psalm-check-type-exact $p = int<0, max> */;
                        return $p;
                    }

                    function scaled(?int $n, ?float $f): void {
                        /** @psalm-suppress PossiblyNullOperand */
                        $int = $n * 3;
                        /** @psalm-check-type-exact $int = int */;
                        /** @psalm-suppress PossiblyNullOperand */
                        $float = 1.5 * $f;
                        /** @psalm-check-type-exact $float = float */;
                    }',
            ],
            'zeroOfANullInALoopIsComputedWithWhatTheLoopDoesNotChange' => [
                'code' => '<?php
                    /**
                     * @param list<int<1, max>|null> $pages
                     * @return list<int<-1, max>>
                     */
                    function previous(array $pages): array {
                        $previous = [];
                        foreach ($pages as $page) {
                            /** @psalm-suppress PossiblyNullOperand */
                            $previous[] = $page - 1;
                        }
                        return $previous;
                    }

                    /**
                     * @param int<1, max>|null $a
                     * @param int<1, max>|null $b
                     */
                    function product(array $xs, ?int $a, ?int $b): void {
                        $p = 0;
                        $s = 0;
                        foreach ($xs as $_) {
                            /** @psalm-suppress PossiblyNullOperand */
                            $p = $a * $b;
                            /** @psalm-suppress PossiblyNullOperand */
                            $s = $a + $b;
                        }
                        /** @psalm-check-type-exact $p = int<0, max> */;
                        /** @psalm-check-type-exact $s = int<0, max> */;
                    }',
            ],
            'zeroOfANullInALoopIsNotComputedWithWhatTheLoopChanges' => [
                'code' => '<?php
                    /**
                     * @param list<3|null> $xs
                     */
                    function f(array $xs): void {
                        $t = 0;
                        foreach ($xs as $x) {
                            /** @psalm-suppress PossiblyNullOperand */
                            $t = $x - $t;
                        }
                        /** @psalm-check-type-exact $t = int */;
                    }',
            ],
            'nullPlusNullIsTheIntZero' => [
                'code' => '<?php
                    function f(?float $a, ?float $b): void {
                        /** @psalm-suppress PossiblyNullOperand */
                        $sum = $a + $b;
                        /** @psalm-check-type-exact $sum = 0|float */;
                    }',
            ],
            'falseAndNullWithAFloatAreAFloat' => [
                'code' => '<?php
                    /** @param int|false $int_or_false */
                    function f($int_or_false, ?float $nullable, ?int $nullable_int, int $i): void {
                        $product = $nullable * 2.5;
                        /** @psalm-check-type-exact $product = float */;
                        $sum = $int_or_false + $i;
                        /** @psalm-check-type-exact $sum = int */;
                        $nullable_int++;
                        /** @psalm-check-type-exact $nullable_int = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseOperand', 'PossiblyNullOperand'],
            ],
            'incrementOfABoolGivesNoInt' => [
                'code' => '<?php
                    /** @param "a"|bool $letter_or_bool */
                    function increment($letter_or_bool): string|bool {
                        $letter_or_bool++;
                        return $letter_or_bool;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'PossiblyInvalidOperand', 'StringIncrement'],
                'php_version' => '8.0',
            ],
            'constantOfABoolAndAnIntIsAnInt' => [
                'code' => '<?php
                    class A {
                        const SUM = true + 1;
                    }
                    $sum = A::SUM;',
                'assertions' => ['$sum===' => 'int'],
                'ignored_issues' => ['InvalidOperand'],
            ],
            'literalNumericStringsAreComputedAsNumbers' => [
                'code' => <<<'PHP'
                    <?php
                    $int = '5' + 1;
                    $float = '12.5' + 1;
                    $exponent = '1e3' + 1;
                    $division = '10' / '5';
                    $modulo = '12.5' % 5;
                    $power = '5' ** 2;
                    $overflow = '9223372036854775808' * 1;
                    PHP,
                'assertions' => [
                    '$int===' => '6',
                    '$float===' => 'float(13.5)',
                    '$exponent===' => 'float(1001)',
                    '$division===' => '2',
                    '$modulo===' => '2',
                    '$power===' => '25',
                    '$overflow===' => 'float(9.223372036854776E+18)',
                ],
            ],
            'literalNumericStringsAreNotComputedWhereTheyStayStrings' => [
                'code' => <<<'PHP'
                    <?php
                    $bytes = '12' | '3';
                    $number = new \BcMath\Number('1') + '1.5';
                    $increment = '5';
                    $increment++;
                    PHP,
                'assertions' => [
                    '$bytes===' => 'string',
                    '$number===' => 'BcMath\Number',
                    '$increment===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'numericStringWithAFloatIsAFloat' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var numeric-string $string */
                    $string = '5';
                    /** @var float $float */
                    $float = 1.5;

                    $product = $string * $float;
                    $sum = $float + $string;
                    $sumOfStrings = $string + $string;
                    $modulo = $string % $float;
                    PHP,
                'assertions' => [
                    '$product===' => 'float',
                    '$sum===' => 'float',
                    '$sumOfStrings===' => 'float|int',
                    '$modulo===' => 'int',
                ],
            ],
            'bitwiseOperationsOfIntegralFloatsAreNotReported' => [
                'code' => '<?php
                    /** @var float $f */
                    $f = 1.5;
                    /** @var int $i */
                    $i = 1;

                    $a = 2.0 | 1;
                    $b = (int) $f & $i;
                    $c = $i ^ (int) round($f);
                    $d = ~4.0;
                    $e = 8.0 >> 1;
                    $g = $i << 2;
                    $h = "a" | "b";',
                'assertions' => [
                    '$a' => 'int',
                    '$d' => 'int',
                    '$e' => 'int',
                    '$g' => 'int',
                    '$h' => 'string',
                ],
            ],
            'bitwiseNotOfAFractionalLiteralIsStillEvaluated' => [
                'code' => '<?php
                    $a = ~1.5;
                    $b = ~-2.5;',
                'assertions' => [
                    '$a===' => '-2',
                    '$b===' => '1',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],
            'divisionAndModuloByANonZeroDivisorAreUnchanged' => [
                'code' => '<?php
                    function f(int $n, float $x, bool $b): void {
                        $a = $n / 2;
                        $c = $n % 3;
                        $d = $x / 0.5;
                        $e = $n % ($b ? 0 : 3);
                        $g = $n / ($b ? 0 : 2);
                        /** @psalm-check-type-exact $a = float|int */;
                        /** @psalm-check-type-exact $c = int<-2, 2> */;
                        /** @psalm-check-type-exact $d = float */;
                        /** @psalm-check-type-exact $e = int<-2, 2> */;
                        /** @psalm-check-type-exact $g = float|int */;
                    }',
            ],
            'divisionOfSmallIntRangesHasTheRangeOfItsIntQuotients' => [
                'code' => '<?php
                    /**
                     * @param int<1, 2> $two
                     * @param int<1, 3> $three
                     * @param int<-1, 1> $sign
                     * @param int<-2, 2> $small
                     * @param int<0, 1000> $large
                     */
                    function f(int $two, int $three, int $sign, int $small, int $large): void {
                        $a = 16 / $two;
                        $b = 16 / $three;
                        $c = $three / 7;
                        $d = $small / $sign;
                        $e = $large / $two;
                        /** @psalm-check-type-exact $a = int<8, 16> */;
                        /** @psalm-check-type-exact $b = float|int<8, 16> */;
                        /** @psalm-check-type-exact $c = float */;
                        /** @psalm-check-type-exact $d = int<-2, 2> */;
                        /** @psalm-check-type-exact $e = float|int */;
                    }

                    $data = rand(0, 1) ? ["some text", 5] : ["asd"];
                    $x = 16 / count($data);',
                'assertions' => [
                    '$x===' => 'int<8, 16>',
                ],
            ],
            'divisionOfAnIntRangeByOrOfTheLargestIntIsComputed' => [
                'code' => '<?php
                    final class Limits {
                        private const MAX = 0x7FFFFFFFFFFFFFFF;

                        /** @param int<1, 2> $n */
                        public function f(int $n): void {
                            $a = self::MAX / $n;
                            $b = $n / 9223372036854775807;
                            /** @psalm-check-type-exact $a = 9223372036854775807|float */;
                            /** @psalm-check-type-exact $b = float */;
                        }
                    }',
            ],
            'bitwiseNot' => [
                'code' => '<?php
                    $a = ~4;
                    $b = ~4.0;
                    $c = ~4.4;
                    $d = ~"a";',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'int',
                    '$d' => 'string',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],
            'bitwiseNotOfAnIntRangeIsTheMirroredRange' => [
                'code' => '<?php
                    /**
                     * @param positive-int $positive
                     * @param int<0, 255> $byte
                     * @param int<min, -1> $negative
                     * @param int-mask<1, 2> $mask
                     */
                    function f(int $positive, int $byte, int $negative, int $mask, int $flags): void {
                        $a = ~$positive;
                        $b = ~$byte;
                        $c = ~$negative;
                        $d = ~$mask;
                        $e = $flags & ~$positive;
                        /** @psalm-check-type-exact $a = int<min, -2> */
                        /** @psalm-check-type-exact $b = int<-256, -1> */
                        /** @psalm-check-type-exact $c = int<0, max> */
                        /** @psalm-check-type-exact $d = -4|-3|-2|-1 */
                        /** @psalm-check-type-exact $e = int */
                    }',
            ],
            'bitwiseNotOfAStringKeepsOnlyItsLength' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $digits
                     * @param class-string $class
                     * @param non-falsy-string $nonFalsy
                     * @param non-empty-literal-string $literal
                     * @param literal-int $literalInt
                     */
                    function f(string $digits, string $class, string $nonFalsy, string $s, string $literal, int $literalInt): void {
                        $a = ~$digits;
                        $b = ~$class;
                        $c = ~$nonFalsy;
                        $d = ~$s;
                        $e = ~$literal;
                        $f = ~$literalInt;
                        /** @psalm-check-type-exact $a = non-empty-string */
                        /** @psalm-check-type-exact $b = non-empty-string */
                        /** @psalm-check-type-exact $c = non-empty-string */
                        /** @psalm-check-type-exact $d = string */
                        /** @psalm-check-type-exact $e = non-empty-literal-string */
                        /** @psalm-check-type-exact $f = literal-int */
                    }',
            ],
            'bitwiseNotOfATemplateOrANumberUsesItsType' => [
                'code' => '<?php
                    /**
                     * @template T of positive-int
                     * @param T $t
                     * @param numeric $n
                     */
                    function f(int $t, $n): void {
                        $a = ~$t;
                        $b = ~$n;
                        /** @psalm-check-type-exact $a = int<min, -2> */
                        /** @psalm-check-type-exact $b = int|non-empty-string */
                    }',
            ],
            'bitwiseNotOfSeveralKindsCombinesTheirResults' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-string
                     * @template K of array-key
                     * @param numeric|string $n
                     * @param array-key $k
                     * @param T|string $t
                     * @param K $key
                     */
                    function f($n, $k, $t, $key): void {
                        $a = ~$n;
                        $b = ~$k;
                        $c = ~$t;
                        $d = ~$key;
                        /** @psalm-check-type-exact $a = int|string */
                        /** @psalm-check-type-exact $b = int|string */
                        /** @psalm-check-type-exact $c = string */
                        /** @psalm-check-type-exact $d = int|string */
                    }',
            ],
            'bitwiseNotOfMixedOrAnIntIsMixed' => [
                'code' => '<?php
                    function f(mixed $m, bool $b): void {
                        if ($b) {
                            $m = 5;
                        }

                        $a = ~$m;
                        /** @psalm-check-type-exact $a = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'bitwiseNotOfTruthyMixedMayBeFalsy' => [
                'code' => '<?php
                    function f(mixed $m, bool $b): void {
                        if (!$m) {
                            return;
                        }

                        if ($b) {
                            $m = 5;
                        }

                        $a = ~$m;
                        /** @psalm-check-type-exact $a = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'bitwiseNotOfAnUnboundedTemplateIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param T|int $u
                     */
                    function f($t, $u): void {
                        $a = ~$t;
                        $b = ~$u;
                        /** @psalm-check-type-exact $a = mixed */
                        /** @psalm-check-type-exact $b = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'decrementedStrings' => [
                'code' => '<?php
                    $empty = "";
                    $empty--;
                    $word = "abc";
                    $word--;
                    $number = "7";
                    $number--;',
                'assertions' => [
                    '$empty===' => '-1',
                    '$word===' => "'abc'",
                    '$number' => 'int',
                ],
                'ignored_issues' => ['StringIncrement'],
            ],
            'stringIncrementSuppressed' => [
                'code' => '<?php
                    $a = "hello";
                    /** @psalm-suppress StringIncrement */
                    $a++;',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'stringIncrementWithCheck' => [
                'code' => '<?php
                    /** @psalm-suppress StringIncrement */
                    for($a = "a"; $a != "z"; $a++){
                        if($a === "b"){
                            echo "b reached";
                        }
                    }',
                'assertions' => [
                    '$a===' => "'z'",
                ],
            ],
            'nullCoalescingAssignment' => [
                'code' => '<?php
                    function foo(?string $s): string {
                        $s ??= "Hello";
                        return $s;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'nullCoalescingArrayAssignment' => [
                'code' => '<?php
                    /**
                     * @param array<string> $arr
                     */
                    function foo(array $arr) : void {
                        $b = [];

                        foreach ($arr as $a) {
                            $b[0] ??= $a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'addArrays' => [
                'code' => '<?php
                    /**
                     * @param array{host?:string} $opts
                     * @return array{host:string|int}
                     */
                    function a(array $opts): array {
                        return $opts + ["host" => 5];
                    }',
            ],
            'addIntToZero' => [
                'code' => '<?php
                    $tick = 0;

                    test($tick + 1);

                    $tick++;

                    test($tick);

                    /**
                     * @psalm-param positive-int $tickedTimes
                     */
                    function test(int $tickedTimes): void {}',
            ],
            'numericPlusIntegerIsIntOrFloat' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function foo(string $s) : void {
                        $s = $s + 1;
                        if (is_int($s)) {}
                    }',
            ],
            'interpolatedStringNotEmpty' => [
                'code' => '<?php
                    /**
                     * @psalm-param non-empty-string $i
                     */
                    function func($i): string
                    {
                        return $i;
                    }

                    function foo(string $a) : void {
                        func("asdasdasd $a");
                    }',
            ],
            'interpolatedStringIntAndHeredocParts' => [
                'code' => '<?php
                    /**
                     * @param positive-int $pos
                     * @param negative-int $neg
                     */
                    function foo(int $pos, int $neg, int $any, string $any_string) : void {
                        $positive = "$pos$any_string";
                        $negative = "{$neg}x";
                        $two_ints = "{$any}{$any}";
                        $one_int = "{$any}$any_string";
                        $heredoc = <<<TXT
                        -$any_string
                        TXT;
                        echo $positive, $negative, $two_ints, $one_int, $heredoc;

                        /** @psalm-check-type-exact $positive = non-falsy-string */
                        /** @psalm-check-type-exact $negative = lowercase-string&non-falsy-string */
                        /** @psalm-check-type-exact $two_ints = lowercase-string&non-falsy-string */
                        /** @psalm-check-type-exact $one_int = non-empty-string */
                        /** @psalm-check-type-exact $heredoc = non-falsy-string */
                    }',
            ],
            'interpolatedStringNonFalsyParts' => [
                'code' => '<?php
                    /**
                     * @param non-falsy-string $falsy
                     * @param non-empty-string $empty
                     */
                    function foo(string $falsy, string $empty, string $any) : void {
                        $dashed = "-$falsy";
                        $joined = "$falsy$any";
                        $two = "$empty$empty";
                        $zero = "0$any";
                        $suffixed = "$any-";
                        $single = "$empty";
                        echo $dashed, $joined, $two, $zero, $suffixed, $single;

                        /** @psalm-check-type-exact $dashed = non-falsy-string */
                        /** @psalm-check-type-exact $joined = non-falsy-string */
                        /** @psalm-check-type-exact $two = non-falsy-string */
                        /** @psalm-check-type-exact $zero = non-empty-string */
                        /** @psalm-check-type-exact $suffixed = non-falsy-string */
                        /** @psalm-check-type-exact $single = non-empty-string */
                    }',
            ],
            'spaceshipOpIsLiteralUnionType' => [
                'code' => '<?php
                    /**
                     * @psalm-param -1|0|1 $i
                     */
                     function onlyZeroOrPlusMinusOne(int $i): int {
                         return $i;
                     }

                     /**
                      * @psalm-param mixed $a
                      * @psalm-param mixed $b
                      */
                     function foo($a, $b): void {
                         onlyZeroOrPlusMinusOne($a <=> $b);
                     }',
            ],
            'spaceshipOfLiterals' => [
                'code' => '<?php
                    $ints = 1 <=> 2;
                    $mixed = 2.5 <=> 2;
                    $strings = "b" <=> "a";
                    $numeric = "1e3" <=> "1000";
                    $other = 1 <=> "a";
                    $union = 1 <=> rand(0, 1);

                    class A {
                        public const ORDER = 1 <=> 2;
                    }
                    $constant = A::ORDER;',
                'assertions' => [
                    '$ints===' => '-1',
                    '$mixed===' => '1',
                    '$strings===' => '1',
                    '$numeric===' => '0',
                    '$other===' => '1',
                    '$union===' => '-1|0|1',
                    '$constant===' => '-1',
                ],
            ],
            'spaceshipOfStringsEndingWithWhitespaceBeforePhp8' => [
                'code' => '<?php
                    $a = "1 " <=> "01";
                    $b = "01" <=> "1 ";',
                'assertions' => [
                    '$a===' => '-1|0|1',
                    '$b===' => '-1|0|1',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'spaceshipOfStringsEndingWithWhitespaceSincePhp8' => [
                'code' => '<?php
                    $a = "1 " <=> "01";',
                'assertions' => [
                    '$a===' => '0',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notAlwaysPositiveBitOperations' => [
                'code' => '<?php

                    $a = 1;
                    $b = 1;
                    $c = 32;
                    $d = 64;
                    $e = 2;

                    if (0 === ($a ^ $b)) {
                        echo "Actually, zero\n";
                    }

                    if (0 === ($a & $e)) {
                        echo "Actually, zero\n";
                    }

                    if (0 === ($a >> $b)) {
                        echo "Actually, zero\n";
                    }

                    if (8 === PHP_INT_SIZE) {
                        if (0 === ($a << $d)) {
                            echo "Actually, zero\n";
                        }
                    }',
            ],
            'IntOverflowMul' => [
                'code' => '<?php
                    $a = (1024 * 1024 * 1024 * 1024 * 1024 * 1024 * 1024);',
                'assertions' => [
                    '$a' => 'float',
                ],
            ],
            'IntOverflowPow' => [
                'code' => '<?php
                    $a = 2 ** 80;',
                'assertions' => [
                    '$a' => 'float',
                ],
            ],
            'IntOverflowPlus' => [
                'code' => '<?php
                    $a = 2**62 - 1 + 2**62;
                    $b = 2**62 + 2**62 - 1; // plus results in a float',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'float',
                ],
            ],
            'IntOverflowPowSub' => [
                'code' => '<?php
                    $a = 2 ** 63;',
                'assertions' => [
                    '$a' => 'float',
                ],
            ],
            'chainedOperationKeepsPossibleFloatOverflow' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPos(): int { return 1; }

                    function chained(): int {
                        $s = getPos() + getPos();
                        $t = $s - 1;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
            ],
            'IntOverflowSub' => [
                'code' => '<?php
                    $a = (1 << 63) - (1 << 20);',
                'assertions' => [
                    '$a' => 'float',
                ],
            ],
            'literalConcatCreatesLiteral' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s1
                     * @param  literal-string $s2
                     * @return literal-string
                     */
                    function foo(string $s1, string $s2): string {
                        return $s1 . $s2;
                    }',
            ],
            'literalConcatCreatesLiteral2' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s1
                     * @return literal-string
                     */
                    function foo(string $s1): string {
                        return $s1 . 2;
                    }',
            ],
            'encapsedStringIncludingLiterals' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s1
                     * @param  literal-string $s2
                     * @return literal-string
                     */
                    function foo(string $s1, string $s2): string {
                        return "Hello $s1 $s2";
                    }',
            ],
            'encapsedStringIncludingLiterals2' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s1
                     * @return literal-string
                     */
                    function foo(string $s1): string {
                        $s2 = 2;
                        return "Hello $s1 $s2";
                    }',
            ],
            'encapsedStringIsInferredAsLiteral' => [
                'code' => '<?php
                    $int = 1;
                    $float = 2.3;
                    $string = "foobar";
                    $interpolated = "{$int}{$float}{$string}";
                ',
                'assertions' => ['$interpolated===' => "'12.3foobar'"],
            ],
            'concatenatedStringIsInferredAsLiteral' => [
                'code' => '<?php
                    $int = 1;
                    $float = 2.3;
                    $string = "foobar";
                    $concatenated = $int . $float . $string;
                ',
                'assertions' => ['$concatenated===' => "'12.3foobar'"],
            ],
            'encapsedNonEmptyNonSpecificLiteralString' => [
                'code' => '<?php
                    /** @var non-empty-literal-string */
                    $string = "foobar";
                    $interpolated = "$string";
                ',
                'assertions' => ['$interpolated===' => 'non-empty-literal-string'],
            ],
            'concatenatedNonEmptyNonSpecificLiteralString' => [
                'code' => '<?php
                    /** @var non-empty-literal-string */
                    $string = "foobar";
                    $concatenated = $string . "";
                ',
                'assertions' => ['$concatenated===' => 'non-empty-literal-string'],
            ],
            'encapsedPossiblyEmptyLiteralString' => [
                'code' => '<?php
                    /** @var "foo"|"" */
                    $foo = "";
                    /** @var "bar"|"" */
                    $bar = "";
                    $interpolated = "{$foo}{$bar}";
                ',
                'assertions' => ['$interpolated===' => "''|'bar'|'foo'|'foobar'"],
            ],
            'literalIntConcatCreatesLiteral' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s1
                     * @param  literal-int $s2
                     * @return literal-string
                     */
                    function foo(string $s1, int $s2): string {
                        return $s1 . $s2;
                    }',
            ],
            'literalIntConcatCreatesLiteral2' => [
                'code' => '<?php
                    /**
                     * @param  literal-int $s1
                     * @return literal-string
                     */
                    function foo(int $s1): string {
                        return "foo" . $s1;
                    }',
            ],
            'numericWithInt' => [
                'code' => '<?php
                    /** @return numeric */
                    function getNumeric(){
                        return 1;
                    }
                    $a = getNumeric();
                    $a++;
                    $b = getNumeric() * 2;
                    $c = 1 - getNumeric();
                    $d = 2;
                    $d -= getNumeric();
                    ',
                'assertions' => [
                    '$a' => 'float|int',
                    '$b' => 'float|int',
                    '$c' => 'float|int',
                    '$d' => 'float|int',
                ],
            ],
            'encapsedStringWithIntIncludingLiterals' => [
                'code' => '<?php
                    /**
                     * @param  literal-int $s1
                     * @param  literal-int $s2
                     * @return literal-string
                     */
                    function foo(int $s1, int $s2): string {
                        return "Hello $s1 $s2";
                    }',
            ],
            'encapsedStringWithIntIncludingLiterals2' => [
                'code' => '<?php
                    /**
                     * @param  literal-int $s1
                     * @return literal-string
                     */
                    function foo(int $s1): string {
                        $s2 = "foo";
                        return "Hello $s1 $s2";
                    }',
            ],
            'NumericStringIncrement' => [
                'code' => '<?php
                    function scope(array $a): int|float {
                        $offset = array_search("foo", $a, false);
                        if(is_numeric($offset)){
                            return ++$offset;
                        }
                        else{
                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'postIncrementOfAStringIsTheStringBeforeIt' => [
                'code' => '<?php
                    $s = "5";
                    $old = $s++;',
                'assertions' => [
                    '$old===' => "'5'",
                    '$s' => 'float|int',
                ],
            ],
            'keyOfAnIncrementedStringItemIsEvaluatedOnce' => [
                'code' => '<?php
                    $i = 0;
                    $a = ["5", "6"];
                    $a[$i++]++;',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => "list{float|int, '6'}",
                ],
            ],
            'NumericStringIncrementLiteral' => [
                'code' => '<?php
                    $a = "123";
                    $b = "123";
                    $a++;
                    ++$b;
                    ',
                'assertions' => [
                    '$a' => 'float|int',
                    '$b' => 'float|int',
                ],
            ],
            'numericStringIncrementOfAnArrayItem' => [
                'code' => '<?php
                    $a = ["k" => "5"];
                    $a["k"]++;

                    /** @var list<numeric-string> */
                    $counts = [];
                    $counts[0]++;
                    --$counts[1];

                    $nested = ["x" => ["y" => "1"]];
                    ++$nested["x"]["y"];',
                'assertions' => [
                    '$a===' => 'array{k: float|int}',
                    '$counts===' => 'list{float|int, float|int, ...<numeric-string>}',
                    '$nested===' => 'array{x: array{y: float|int}}',
                ],
            ],
            'incrementOfAnArrayItemEvaluatesItsKeyOnce' => [
                'code' => '<?php
                    $i = 0;
                    $a = ["1", "2", "3"];
                    $a[$i++]++;

                    $j = 0;
                    $b = [1, 2, 3];
                    $b[$j++]++;

                    $k = 0;
                    $c = ["1", "2", "3"];
                    --$c[$k++];',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => "list{float|int, '2', '3'}",
                    '$j===' => '1',
                    '$b===' => 'list{2, 2, 3}',
                    '$k===' => '1',
                    '$c===' => "list{0, '2', '3'}",
                ],
            ],
            'incrementInLoop' => [
                'code' => '<?php
                    for ($i = 0; $i < 10; $i++) {
                        if (rand(0,1)) {
                            break;
                        }
                    }
                    for ($j = 100; $j < 110; $j++) {
                        if (rand(0,1)) {
                            break;
                        }
                    }',
                'assertions' => [
                    '$i' => 'int<0, 10>',
                    '$j' => 'int<100, 110>',
                ],
            ],
            'decrementInLoop' => [
                'code' => '<?php
                    for ($i = 10; $i > 0; $i--) {
                        if (rand(0,1)) {
                            break;
                        }
                    }
                    for ($j = 110; $j > 100; $j--) {
                        if (rand(0,1)) {
                            break;
                        }
                    }',
                'assertions' => [
                    '$i' => 'int<0, 10>',
                    '$j' => 'int<100, 110>',
                ],
            ],
            'plusAssignOfAnIntToALiteralInALoopIsNotOneSided' => [
                'code' => '<?php
                    /** @param list<int> $deltas */
                    function report(array $deltas, bool $apply): void {
                        foreach ($deltas as $delta) {
                            $score = 10;
                            if ($apply) {
                                $score += $delta;
                            }
                            if ($score < 10) {
                                echo "penalty";
                            }
                        }
                    }',
            ],
            'minusAssignOfAnIntFromALiteralInALoopIsNotOneSided' => [
                'code' => '<?php
                    /** @param list<int> $deltas */
                    function report(array $deltas): void {
                        foreach ($deltas as $delta) {
                            $left = 100;
                            $left -= $delta;
                            if ($left >= 100) {
                                echo "nothing spent";
                            }
                        }
                    }',
            ],
            'plusAssignOfAnIntPropertyToALiteralInALoopIsNotOneSided' => [
                'code' => '<?php
                    final class Line {
                        public int $depth = 0;
                    }

                    /** @param list<Line> $lines */
                    function indent(array $lines): void {
                        foreach ($lines as $line) {
                            $indent = 4;
                            $indent += $line->depth;
                            if ($indent < 4) {
                                echo "dedent";
                            }
                        }
                    }',
            ],
            'minusAssignOfAnIntFromALiteralInAWhileLoopIsNotOneSided' => [
                'code' => '<?php
                    /** @param list<int> $amounts */
                    function f(array $amounts): void {
                        while ($amounts) {
                            $amount = array_pop($amounts);
                            $n = 5;
                            $n -= $amount;
                            if ($n > 4) {
                                echo "more";
                            }
                        }
                    }',
            ],
            'plusAssignOfANegativeLiteralInALoopThatBreaksIsNotNonNegative' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $i = 0;
                        foreach ($xs as $_) {
                            $i += -2;
                            break;
                        }
                        if ($i < 0) {
                            echo "negative";
                        }
                    }',
            ],
            'minusAssignOfANegativeLiteralInALoopStillWidens' => [
                'code' => '<?php
                    $i = 0;
                    while (rand(0, 1)) {
                        $i -= -2;
                    }',
                'assertions' => [
                    '$i===' => '0|int<2, max>',
                ],
            ],
            'plusAssignOfAStableLiteralVariableInALoopStillWidens' => [
                'code' => '<?php
                    $x = 0;
                    $s = 2;
                    while (rand(0, 1)) {
                        $x += $s;
                    }',
                'assertions' => [
                    '$x===' => '0|int<2, max>',
                ],
            ],
            'minusAssignOfAStableLiteralVariableInALoopStillWidens' => [
                'code' => '<?php
                    $x = 0;
                    $s = 2;
                    while (rand(0, 1)) {
                        $x -= $s;
                    }',
                'assertions' => [
                    '$x===' => '0|int<min, -2>',
                ],
            ],
            'plusAssignOfAZeroOrOneInALoopKeepsTheLowerBound' => [
                'code' => '<?php
                    /**
                     * @param list<bool> $flags
                     * @return int<0, max>
                     */
                    function f(array $flags): int {
                        $count = 0;
                        foreach ($flags as $flag) {
                            $count += $flag ? 1 : 0;
                        }
                        return $count;
                    }

                    /**
                     * @param list<bool> $flags
                     * @return int<min, 0>
                     */
                    function g(array $flags): int {
                        $count = 0;
                        foreach ($flags as $flag) {
                            $count -= $flag ? 1 : 0;
                        }
                        return $count;
                    }',
            ],            'incrementOfTheMaxIntLiteralInALoopDoesNotCrash' => [
                'code' => '<?php
                    $i = 9223372036854775807;
                    while (rand(0, 1)) {
                        $i++;
                    }',
                'assertions' => [
                    '$i' => 'float|int',
                ],
            ],
            'decrementOfTheMinIntLiteralInALoopDoesNotCrash' => [
                'code' => '<?php
                    $i = -9223372036854775807 - 1;
                    while (rand(0, 1)) {
                        $i--;
                    }',
                'assertions' => [
                    '$i' => 'float|int',
                ],
            ],
            'coalesceStatementWithThrowOrExitNarrowsTheLeftOperand' => [
                'code' => '<?php
                    /** @var ?string $a */
                    $a = null;
                    $a ?? throw new RuntimeException();
                    $afterThrow = $a;

                    /** @var ?string $b */
                    $b = null;
                    $b ?? exit(1);
                    $afterExit = $b;',
                'assertions' => [
                    '$afterThrow===' => 'string',
                    '$afterExit===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryWithAThrowingBranchNarrowsByTheOtherBranch' => [
                'code' => '<?php
                    /** @var ?string $a */
                    $a = null;
                    $a !== null ? 1 : throw new RuntimeException();
                    $afterElseThrows = $a;

                    /** @var ?string $b */
                    $b = null;
                    isset($b) ? 1 : throw new RuntimeException();
                    $afterIsset = $b;

                    /** @var ?string $c */
                    $c = null;
                    $c === null ? throw new RuntimeException() : 1;
                    $afterIfThrows = $c;',
                'assertions' => [
                    '$afterElseThrows===' => 'string',
                    '$afterIsset===' => 'string',
                    '$afterIfThrows===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryWithAThrowingBranchKeepsWhatItsConditionRulesOut' => [
                'code' => '<?php
                    function elseThrows(?string $a, ?string $b): int {
                        ($a !== null || $b !== null) ? 1 : throw new RuntimeException();

                        return $a === null ? strlen($b) : 1;
                    }

                    function ifThrows(?string $a, ?string $b): int {
                        ($a === null && $b === null) ? throw new RuntimeException() : 1;

                        return $a === null ? strlen($b) : 1;
                    }

                    function armOfAMatch(?string $a, ?string $b): int {
                        $x = match (true) {
                            $a !== null, $b !== null => 1,
                            default => throw new RuntimeException(),
                        };

                        return $a === null ? strlen($b) : $x;
                    }

                    function inBothBranches(bool $c, ?string $a, ?string $b): int {
                        $c
                            ? ($a === null && $b === null ? throw new RuntimeException() : 1)
                            : ($a === null && $b === null ? throw new LogicException() : 2);

                        return $a === null ? strlen($b) : 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchAndCoalesceThatThrowAreCheckedAgainInALoop' => [
                'code' => '<?php
                    function maybe(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    while (rand(0, 1)) {
                        echo match (maybe()) {
                            "a", "b" => 1,
                            default => throw new RuntimeException(),
                        };
                        echo maybe() ?? throw new RuntimeException();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryThatThrowsInAConditionThatReassignsItsVariable' => [
                'code' => '<?php
                    function maybe(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $a, ?string $b): int {
                        if (strlen(($a !== null || $b !== null) ? "a" : throw new RuntimeException()) > rand(0, 1)
                            && ($a = maybe()) === null
                        ) {
                            return $b === null ? 1 : 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryBranchThatAssignsKeepsWhatStillHoldsOfTheAssignedVariable' => [
                'code' => '<?php
                    function f(?string $a, ?string $b): int {
                        if ($a === null && $b === null) {
                            return 0;
                        }

                        rand(0, 1) ? ($a = "a") : 1;

                        return $a === null ? strlen($b) : 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableABranchOfATernaryDefinesIsDefinedUnderTheSameCondition' => [
                'code' => '<?php
                    function f(bool $c): int {
                        $c ? ($x = 1) : 2;

                        return $c ? $x : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'whatBothBranchesOfATernaryKnowIsKnownAfterIt' => [
                'code' => '<?php
                    final class O {
                        public ?string $s = null;
                    }

                    /** @psalm-assert !null $x */
                    function notNull(?string $x): void {
                        if ($x === null) {
                            throw new RuntimeException();
                        }
                    }

                    function maybe(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function asserted(O $o): int {
                        rand(0, 1) ? notNull($o->s) : notNull($o->s);

                        return strlen($o->s);
                    }

                    function assertedOrAssigned(O $o): int {
                        rand(0, 1) ? notNull($o->s) : ($o->s = "a");

                        return strlen($o->s);
                    }

                    /** @param array<string, ?string> $a */
                    function item(array $a, string $k): int {
                        isset($a[$k]) ? 1 : ($a[$k] = "a");

                        return strlen($a[$k]);
                    }

                    function assignedByTheCondition(): int {
                        (rand(0, 1) || ($x = maybe()) === null) ? ($x = "a") : 1;

                        return strlen($x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableANestedTernaryPossiblyDefinesKeepsItsType' => [
                'code' => '<?php
                    function inOneBranch(): void {
                        rand(0, 1) ? (rand(0, 1) ? ($x = 1) : 2) : 3;

                        /** @psalm-check-type-exact $x? = 1 */;
                    }

                    function inBothBranches(): void {
                        rand(0, 1) ? (rand(0, 1) ? ($y = 1) : 2) : ($y = 3);

                        /** @psalm-check-type-exact $y? = 1|3 */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.0',
            ],
            'mixedVariableABranchOfATernaryAssignsKeepsTheAssignedType' => [
                'code' => '<?php
                    /** @var mixed */
                    $m = $GLOBALS["m"];
                    rand(0, 1) ? ($m = 1) : 2;

                    /** @var array<string, mixed> */
                    $a = $GLOBALS["a"];
                    isset($a["k"]) ? 1 : ($a["k"] = 1);
                    $v = $a["k"];',
                'assertions' => [
                    '$m===' => '1|mixed',
                    '$v===' => '1|mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'coalesceWithThrowNarrowsAnArrayOffsetAndACallArgument' => [
                'code' => '<?php
                    /** @var array{k?: string} $arr */
                    $arr = [];
                    $arr["k"] ?? throw new RuntimeException();
                    $offset = $arr["k"];

                    /** @var ?int $n */
                    $n = null;
                    $length = abs($n ?? throw new RuntimeException());
                    $afterCall = $n;',
                'assertions' => [
                    '$offset===' => 'string',
                    '$afterCall===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'coalesceThatNeverReturnsNarrowsWhatItsLeftOperandReads' => [
                'code' => '<?php
                    final class Node {
                        public int $size = 1;
                        public ?int $limit = null;
                        public ?Node $next = null;

                        public function limit(): ?int {
                            return $this->limit;
                        }

                        public function next(): ?Node {
                            return $this->next;
                        }
                    }

                    /** @psalm-immutable */
                    final class Options {
                        /** @param array{max?: int} $values */
                        public function __construct(private ?int $min, private array $values) {}

                        public function min(): ?int {
                            return $this->min;
                        }

                        /** @return array{max?: int} */
                        public function values(): array {
                            return $this->values;
                        }
                    }

                    function maybe(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function fail(): never {
                        exit(1);
                    }

                    function nullsafeCall(?Node $node): int {
                        $limit = $node?->limit() ?? throw new Exception();

                        return $node->size + $limit;
                    }

                    function nullsafeCalls(?Node $node): int {
                        $node?->next()?->limit() ?? exit(1);

                        return $node->size;
                    }

                    function propertyOfANullsafeCall(?Node $node): int {
                        $node?->next()->limit ?? throw new Exception();

                        return $node->size;
                    }

                    function assignment(): int {
                        ($value = maybe()) ?? exit(1);

                        return $value;
                    }

                    function rememberedCall(Options $options): int {
                        $options->min() ?? fail();

                        return $options->min();
                    }

                    function itemOfARememberedCall(Options $options): int {
                        $options->values()["max"] ?? throw new Exception();

                        return $options->values()["max"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceOfAValueThatIsAlwaysSetIsTheValue' => [
                'code' => '<?php
                    function number(): int {
                        return 1;
                    }

                    function nothing(): void {}

                    $call = number() ?? "default";
                    $assignment = ($number = number()) ?? "default";
                    $void = nothing() ?? "default";

                    $array = ["content-type" => number()];
                    echo $array["content-type"];
                    $item = $array["content-type"] ?? "default";

                    final class Keys {
                        public static string $current = "a";
                    }

                    /** @var array<string, int> $numbers */
                    $numbers = [];
                    echo $numbers[Keys::$current];
                    $itemUnderAProperty = $numbers[Keys::$current] ?? "default";

                    /** @var array<string, string> $names */
                    $names = [];
                    echo $numbers[$names[Keys::$current]];
                    $itemUnderANestedProperty = $numbers[$names[Keys::$current]] ?? "default";',
                'assertions' => [
                    '$call===' => 'int',
                    '$assignment===' => 'int',
                    '$void===' => "'default'",
                    '$item===' => 'int',
                    '$itemUnderAProperty===' => "'default'|int",
                    '$itemUnderANestedProperty===' => "'default'|int",
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull', 'TypeDoesNotContainType'],
            ],
            'ternaryWithAThrowingBranchKeepsTheAssignmentOfTheOtherBranch' => [
                'code' => '<?php
                    /** @var bool $flag */
                    $flag = true;
                    $flag ? ($made = 5) : throw new RuntimeException();
                    $afterAssignment = $made;',
                'assertions' => [
                    '$afterAssignment===' => '5',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'elvisWithThrowNarrowsByTheTypeCheck' => [
                'code' => '<?php
                    /** @var mixed $n */
                    $n = 1;
                    is_numeric($n) ?: throw new RuntimeException();
                    $afterElvis = $n;',
                'assertions' => [
                    '$afterElvis===' => 'numeric',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryWithoutAThrowingBranchKeepsTheOriginalType' => [
                'code' => '<?php
                    /** @var ?string $a */
                    $a = null;
                    $a !== null ? 1 : 2;
                    $unchanged = $a;',
                'assertions' => [
                    '$unchanged===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'coalesceFilterOutNullEvenWithTernary' => [
                'code' => '<?php

                    interface FooInterface
                    {
                        public function toString(): ?string;
                    }

                    function example(object $foo): string
                    {
                        return ($foo instanceof FooInterface ? $foo->toString() : null) ?? "Not a stringable foo";
                    }',
            ],
            'handleLiteralInequalityWithInts' => [
                'code' => '<?php

                    /**
                     * @param int<0, max> $i
                     * @return int<1, max>
                     */
                    function toPositiveInt(int $i): int
                    {
                        if ($i !== 0) {
                            return $i;
                        }
                        return 1;
                    }',
            ],
            'calculateLiteralResultForFloats' => [
                'code' => '<?php
                    $foo = 1.0 + 2.0;
                ',
                'assertions' => ['$foo===' => 'float(3)'],
            ],
            'concatNonEmptyReturnNonFalsyString' => [
                'code' => '<?php
                    /** @var  non-empty-string $s1 */
                    $s1 = "0";
                    /** @var  non-empty-string $s1 */
                    $s2 = "0";

                    $a = $s1.$s2;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                ],
            ],
            'concatNumericWithNonEmptyReturnNonFalsyString' => [
                'code' => '<?php
                    /** @var  numeric-string $s1 */
                    $s1 = "1";
                    /** @var  non-empty-string $s2 */
                    $s2 = "0";

                    $a = $s1.$s2;
                    $b = $s2.$s1;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                ],
            ],
            'concatNumberWithPossiblyEmptyStringMayBeZero' => [
                'code' => '<?php
                    /** @var int $i */
                    $i = 0;
                    /** @var float $f */
                    $f = 0.0;
                    /** @var numeric-string $n */
                    $n = "0";
                    /** @var string $s */
                    $s = "";

                    $a = $i . $s;
                    $b = $s . $i;
                    $c = $f . $s;
                    $d = $n . $s;
                    $label = ($i . $s) ?: "none";',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$label===' => 'non-falsy-string',
                ],
            ],
            'concatNonZeroNumberOrTwoNonEmptyPartsIsNonFalsy' => [
                'code' => '<?php
                    /** @var positive-int $p */
                    $p = 1;
                    /** @var int $i */
                    $i = 0;
                    /** @var string $s */
                    $s = "";
                    /** @var non-empty-string $ne */
                    $ne = "0";

                    $a = $p . $s;
                    $b = $s . $p;
                    $c = $i . $ne;
                    $d = $ne . $i;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'non-falsy-string',
                    '$d===' => 'non-falsy-string',
                ],
            ],
            'concatOfManyNonFalsyLiteralsIsANonFalsyLiteralString' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function takesNonFalsy(string $s): void {}

                    /** @param literal-string $s */
                    function takesLiteral(string $s): void {}

                    /**
                     * @param "Mon"|"Tue"|"Wed"|"Thu"|"Fri"|"Sat"|"Sun" $day
                     * @param "Jan"|"Feb"|"Mar"|"Apr"|"May"|"Jun"|"Jul"|"Aug"|"Sep"|"Oct"|"Nov"|"Dec" $month
                     */
                    function f(string $day, string $month): void {
                        $concatenated = $day . " " . $month;
                        $interpolated = "$day $month";
                        /** @psalm-check-type-exact $concatenated = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $interpolated = literal-string&non-falsy-string */
                        takesNonFalsy($concatenated);
                        takesNonFalsy($interpolated);
                        takesLiteral($concatenated);
                        takesLiteral($interpolated);
                    }',
            ],
            'concatOfLiteralStringsIsNonFalsyWhenTwoPartsAreNonEmptyOrOneIsNonFalsy' => [
                'code' => '<?php
                    /**
                     * @param literal-string $literal
                     * @param non-empty-literal-string $non_empty
                     * @param literal-string&non-falsy-string $non_falsy
                     * @param non-falsy-string $any_non_falsy
                     * @param lowercase-string $lowercase
                     */
                    function f(
                        string $literal,
                        string $non_empty,
                        string $non_falsy,
                        string $any_non_falsy,
                        string $lowercase,
                    ): void {
                        $a = $non_empty . $non_empty;
                        $b = $literal . $non_falsy;
                        $c = $non_falsy . $literal;
                        $d = $non_empty . $literal;
                        $e = $literal . $literal;
                        $f = $non_falsy . $any_non_falsy;
                        $g = $non_falsy . $lowercase;
                        $h = $non_empty . 0;
                        $i = "$non_empty$literal$non_empty";
                        $j = "$literal$non_empty";
                        /** @psalm-check-type-exact $a = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $b = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $c = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $d = non-empty-literal-string */
                        /** @psalm-check-type-exact $e = literal-string */
                        /** @psalm-check-type-exact $f = non-falsy-string */
                        /** @psalm-check-type-exact $g = non-falsy-string */
                        /** @psalm-check-type-exact $h = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $i = literal-string&non-falsy-string */
                        /** @psalm-check-type-exact $j = non-empty-literal-string */
                    }',
            ],
            'coalesceOnSeveralCallsOfOneExpressionKeepsTheirOwnTypes' => [
                'code' => '<?php
                    function getInt(): ?int {
                        return null;
                    }

                    function getString(): ?string {
                        return null;
                    }

                    $a = getInt() ?? getString() ?? 1.5;
                    $b = [getInt() ?? "x", getString() ?? 2];',
                'assertions' => [
                    '$a===' => 'float(1.5)|int|string',
                    '$b===' => 'list{\'x\'|int, 2|string}',
                ],
            ],
            'concatMixedWithNonFalsyLiteralReturnsNonFalsyString' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = 1;

                    $a = "<?xml encoding=\"UTF-8\">" . $m;
                    $b = $m . "<?xml encoding=\"UTF-8\">";',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'concatMixedWithNonFalsyStringReturnsNonFalsyString' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = 1;
                    /** @var non-falsy-string $s */
                    $s = "ab";

                    $a = $s . $m;
                    $b = $m . $s;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'concatMixedWithAnIntOrAnArrayKey' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = 1;
                    /** @var positive-int $p */
                    $p = 1;
                    /** @var int $i */
                    $i = 1;
                    /** @var array-key $k */
                    $k = 1;

                    $a = $m . $p;
                    $b = $m . $i;
                    $c = $m . $m;
                    $d = $m . $k;',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'string',
                    '$d===' => 'string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'concatMixedWithNonEmptyStringReturnsNonEmptyString' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = 1;
                    /** @var non-empty-string $s */
                    $s = "0";

                    $a = $s . $m;
                    $b = $m . $s;
                    $c = "0" . $m;',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'concatMixedWithPossiblyEmptyStringReturnsString' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = 1;
                    /** @var string $s */
                    $s = "";

                    $a = $s . $m;
                    $b = "" . $m;
                    $c = $m . $m;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                    '$c===' => 'string',
                ],
                'ignored_issues' => ['MixedOperand'],
            ],
            'unaryOperatorsOfLiteralStrings' => [
                'code' => '<?php
                    $int = +"12";
                    $negative = -"12";
                    $float = +"1.5";
                    $overflow = -"9223372036854775808";
                    $string = +(string) getenv("A");

                    class A {
                        public const PLUS = +"12";
                        public const MINUS = -"12";
                        public const BOOL = +true;
                    }
                    $plus = A::PLUS;
                    $minus = A::MINUS;
                    $bool = A::BOOL;',
                'assertions' => [
                    '$int===' => '12',
                    '$negative===' => '-12',
                    '$float===' => 'float(1.5)',
                    '$overflow===' => 'float(-9.223372036854776E+18)',
                    '$string===' => 'float|int',
                    '$plus===' => '12',
                    '$minus===' => '-12',
                    '$bool===' => 'int',
                ],
            ],
            'unaryOperatorsOfArraysAndPlainObjectsAreMixed' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string-map<T, T> $map
                     */
                    function negate(array $array, stdClass $object, array $map): void {
                        $minus = -$array;
                        /** @psalm-check-type-exact $minus = mixed */
                        $plus = +$array;
                        /** @psalm-check-type-exact $plus = mixed */
                        $negated_object = -$object;
                        /** @psalm-check-type-exact $negated_object = mixed */
                        $negated_map = -$map;
                        /** @psalm-check-type-exact $negated_map = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidOperand', 'MixedAssignment'],
            ],
            'unaryOperatorsOfObjectsThatMayBeNumbersAreNotReported' => [
                'code' => '<?php
                    class XmlChild extends SimpleXMLElement {}
                    final class XmlGrandchild extends XmlChild {}
                    final class Plain {}

                    /**
                     * @template T of SimpleXMLElement|Plain
                     * @param T&Countable $template
                     * @param Countable&Stringable $intersection
                     */
                    function negate(
                        SimpleXMLElement $xml,
                        XmlChild $child,
                        XmlGrandchild $grandchild,
                        Countable $interface,
                        object $object,
                        $template,
                        $intersection,
                        ?bool $scalar,
                    ): int {
                        return -$grandchild + -$xml + -$child + -$interface + -$object
                            + -$template + -$intersection + +$scalar;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unaryMinusOverflows' => [
                'code' => <<<'PHP'
                    <?php
                    $a = -(1 << 63);
                    PHP,
                'assertions' => [
                    '$a===' => 'float(9.223372036854776E+18)',
                ],
            ],
            'unaryOperatorsOfAValueThatMayBeAFloat' => [
                'code' => '<?php
                    /** @return numeric */
                    function getNumeric() {
                        return 1.5;
                    }

                    /** @return scalar */
                    function getScalar() {
                        return 1.5;
                    }

                    /** @return array-key */
                    function getArrayKey() {
                        return "1.5";
                    }

                    /**
                     * @template T of float
                     * @param T $x
                     */
                    function negateTemplate($x): float {
                        $r = -$x;
                        /** @psalm-check-type-exact $r = float */
                        return $r;
                    }

                    $a = -getNumeric();
                    $b = +getNumeric();
                    $c = -getScalar();
                    $d = -getArrayKey();
                    $e = -true;',
                'assertions' => [
                    '$a===' => 'float|int',
                    '$b===' => 'float|int',
                    '$c===' => 'float|int',
                    '$d===' => 'float|int',
                    '$e===' => 'int',
                ],
            ],
            'unaryOperatorsOfAMixedOperandAreMixed' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function negateTemplate($x): void {
                        $r = -$x;
                        /** @psalm-check-type-exact $r = mixed */
                    }
',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'unaryOperatorsOfConstantsGiveANumber' => [
                'code' => '<?php
                    class C {
                        /** @var numeric */
                        const NUMERIC = 1.5;
                        const NEGATED_STRING = -"1.5";
                        const NEGATED_NUMERIC = -self::NUMERIC;
                        const NEGATED_INT = -5;
                    }

                    $a = C::NEGATED_STRING;
                    $b = C::NEGATED_NUMERIC;
                    $c = C::NEGATED_INT;',
                'assertions' => [
                    '$a===' => 'float(-1.5)',
                    '$b===' => 'float|int',
                    '$c===' => '-5',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.0',
            ],
            'bitwiseOperationsOfIntRanges' => [
                'code' => <<<'PHP'
                    <?php
                    $flags = rand(0, 1) | (rand(0, 1) << 1);
                    $or = rand(0, 5) | rand(2, 9);
                    $xor = rand(0, 5) ^ rand(2, 9);
                    $and = rand(0, 5) & rand(2, 9);
                    $shift = rand(0, 5) << rand(2, 9);
                    $bit = rand(0, 1) | rand(0, 1);
                    $negativeOr = rand(-3, 5) | rand(2, 9);
                    $negativeShift = rand(-3, 5) << rand(0, 2);
                    $negativeShiftBy = rand(0, 5) << rand(-3, 2);
                    PHP,
                'assertions' => [
                    '$flags===' => 'int<0, 3>',
                    '$or===' => 'int<0, 15>',
                    '$xor===' => 'int<0, 15>',
                    '$and===' => 'int<0, 5>',
                    '$shift===' => 'int<0, 2560>',
                    '$bit===' => 'int<0, 1>',
                    '$negativeOr===' => 'int',
                    '$negativeShift===' => 'int',
                    '$negativeShiftBy===' => 'int',
                ],
            ],
            'bitwiseAndWithANonNegativeOperandIsBoundedByIt' => [
                'code' => <<<'PHP'
                    <?php
                    function getInt(): int {
                        return 1;
                    }
                    $i = getInt();
                    $low = $i & 0x0F;
                    $lowLeft = 0x0F & $i;
                    $zero = $i & 0;
                    $negativeRange = rand(-5, 3) & 6;
                    /** @var int<0, max> $u */
                    $u = 5;
                    $unbounded = $i & $u;
                    $negative = $i & -1;
                    $mixedSigns = $i & rand(-5, 3);
                    $byRange = $i & rand(0, 7);
                    PHP,
                'assertions' => [
                    '$low===' => 'int<0, 15>',
                    '$lowLeft===' => 'int<0, 15>',
                    '$zero===' => '0',
                    '$negativeRange===' => 'int<0, 6>',
                    '$unbounded===' => 'int<0, max>',
                    '$negative===' => 'int',
                    '$mixedSigns===' => 'int',
                    '$byRange===' => 'int<0, 7>',
                ],
            ],
            'bitwiseAndMaskedOperandsMultiplicationOverflow' => [
                'code' => <<<'PHP'
                    <?php
                    function getInt(): int {
                        return 1;
                    }
                    $i = getInt();
                    $j = getInt();
                    $r = ($i & 0xFFFFFFFF) * ($j & 0xFFFFFFFF);
                    $byLiteral = ($i & 0xFFFFFFFFFFFF) * 1000000;
                    $fits = ($i & 0xFF) * ($j & 0xFF);
                    /** @var int<-4294967295, 4294967295> $s */
                    $s = 1;
                    $bothSigns = $s * ($j & 0xFFFFFFFF);
                    /** @var int<-4294967295, 1> $n */
                    $n = 1;
                    $onlyMinOverflows = $n * ($j & 0xFFFFFFFF);
                    PHP,
                'assertions' => [
                    '$r===' => 'int<0, max>',
                    '$byLiteral===' => 'int<0, max>',
                    '$fits===' => 'int<0, 65025>',
                    '$bothSigns===' => 'int',
                    '$onlyMinOverflows===' => 'int<min, 4294967295>',
                ],
            ],
            'bitwiseOperationsOfUnboundedIntRanges' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var int<0, max> $u */
                    $u = 5;
                    $andRight = $u & rand(0, 5);
                    $andLeft = rand(0, 5) & $u;
                    $andBoth = $u & $u;
                    $orLeft = $u | rand(0, 5);
                    $orRight = rand(0, 5) | $u;
                    $xor = $u ^ rand(0, 5);
                    $shiftLeft = $u << rand(0, 2);
                    $shiftBy = rand(0, 2) << $u;
                    PHP,
                'assertions' => [
                    '$andRight===' => 'int<0, 5>',
                    '$andLeft===' => 'int<0, 5>',
                    '$andBoth===' => 'int<0, max>',
                    '$orLeft===' => 'int',
                    '$orRight===' => 'int',
                    '$xor===' => 'int',
                    '$shiftLeft===' => 'int',
                    '$shiftBy===' => 'int',
                ],
            ],
            'bitwiseOperationsOfIntRangesNearTheIntegerLimits' => [
                'code' => <<<'PHP'
                    <?php
                    $fits = rand(0, 1) << rand(60, 62);
                    $overflows = rand(0, 3) << rand(60, 62);
                    $shiftedOut = rand(0, 1) << rand(60, 63);
                    $edge = rand(0, 4611686018427387903) << rand(0, 1);
                    $overEdge = rand(0, 4611686018427387904) << rand(0, 1);
                    $sixtyTwoBits = rand(0, 4611686018427387903) | rand(0, 1);
                    $sixtyThreeBits = rand(0, 4611686018427387904) | rand(0, 1);
                    PHP,
                'assertions' => [
                    '$fits===' => 'int<0, 4611686018427387904>',
                    '$overflows===' => 'int',
                    '$shiftedOut===' => 'int',
                    '$edge===' => 'int<0, 9223372036854775806>',
                    '$overEdge===' => 'int',
                    '$sixtyTwoBits===' => 'int<0, 4611686018427387903>',
                    '$sixtyThreeBits===' => 'int<0, 9223372036854775807>',
                ],
            ],
            'concatenatesLiteralsWithSmallIntRanges' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @var 'a'|'b' $a
                     * @var int<0, 2> $c
                     * @var int<-1, 1> $negative
                     * @var int<0, 1> $bit
                     * @var int<0, 62> $widest
                     * @var int<0, 63> $tooWide
                     * @var int<0, max> $unbounded
                     * @var int<-9223372036854775808, 9223372036854775807> $everything
                     */
                    $right = $a . $c;
                    $left = $c . $a;
                    $both = $bit . $bit;
                    $minus = $a . $negative;
                    $fits = '.' . $widest;
                    $wide = '.' . $tooWide;
                    $open = $a . $unbounded;
                    $all = $a . $everything;
                    PHP,
                'assertions' => [
                    '$right===' => "'a0'|'a1'|'a2'|'b0'|'b1'|'b2'",
                    '$left===' => "'0a'|'0b'|'1a'|'1b'|'2a'|'2b'",
                    '$both===' => "'00'|'01'|'10'|'11'",
                    '$minus===' => "'a-1'|'a0'|'a1'|'b-1'|'b0'|'b1'",
                    '$fits===' => self::sortedLiteralUnion("'.", range(0, 62)),
                    '$wide===' => 'lowercase-string&non-falsy-string',
                    '$open===' => 'lowercase-string&non-falsy-string',
                    '$all===' => 'lowercase-string&non-falsy-string',
                ],
            ],
            'invalidArrayOperations' => [
                'code' => <<<'PHP'
                    <?php

                    $a1 = 1 + [];
                    $a2 = [] + 1;
                    // This is the one exception to this rule
                    $a3 = [] + [];

                    $b1 = 1 - [];
                    $b2 = [] - 1;
                    $b3 = [] - [];

                    $c1 = 1 * [];
                    $c2 = [] * 1;
                    $c3 = [] * [];

                    $d1 = 1 / [];
                    $d2 = [] / 1;
                    $d3 = [] / [];

                    $e1 = 1 ** [];
                    $e2 = [] ** 1;
                    $e3 = [] ** [];

                    $f1 = 1 % [];
                    $f2 = [] % 1;
                    $f3 = [] % [];

                    PHP,
                'assertions' => [
                    '$a1' => 'float|int',
                    '$a2' => 'float|int',
                    '$a3' => 'array<never, never>',
                    '$b1' => 'float|int',
                    '$b2' => 'float|int',
                    '$b3' => 'float|int',
                    '$c1' => 'float|int',
                    '$c2' => 'float|int',
                    '$c3' => 'float|int',
                    '$d1' => 'float|int',
                    '$d2' => 'float|int',
                    '$d3' => 'float|int',
                    '$e1' => 'float|int',
                    '$e2' => 'float|int',
                    '$e3' => 'float|int',
                    '$f1' => 'int',
                    '$f2' => 'int',
                    '$f3' => 'int',
                ],
                'ignored_issues' => ['InvalidOperand'],
            ],
            'firstClassCallableInSubstrComparison' => [
                'code' => '<?php
                    if (substr(...) === "x") {}
                    if (substr(...) != "x") {}',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'substrNamedArgumentsInAnotherOrder' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return substr(string: $s, length: 5, offset: 1) === "abcd";
                    }
                    function g(string $s): bool {
                        return substr(length: 5, offset: -1, string: $s) !== "abcd";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionNamedSubstrOfAnotherNamespaceReturnsAnyLength' => [
                'code' => '<?php
                    namespace Lib {
                        function substr(string $s, int $offset, int $length): string { return $s . $offset . $length; }
                    }

                    namespace App {
                        function substr(string $s, int $offset, int $length): string { return $s . $offset . $length; }

                        function f(string $s): bool {
                            return substr($s, 0, 2) === "abcdef" || \Lib\substr($s, 0, 2) === "abcdef";
                        }
                    }

                    namespace Other {
                        use function Lib\substr;

                        function f(string $s): bool {
                            return substr($s, 0, 2) === "abcdef";
                        }
                    }',
            ],
            'substrShorterLiteralIsPossible' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return substr($s, 0, 3) === "ab";
                    }
                    function g(string $s): bool {
                        return substr($s, -3) !== "ab";
                    }
                    function h(string $s): bool {
                        return substr($s, 1, 3) == "";
                    }
                    function i(string $s): bool {
                        return substr($s, 0, 3) === "abc";
                    }
                    function j(string $s, bool $b): bool {
                        $l = $b ? "ab" : "abcdef";
                        return substr($s, 0, 3) === $l;
                    }
                    function k(string $s, bool $b): bool {
                        $l = $b ? "ab" : "abcdef";
                        return substr($s, 0, 3) !== $l;
                    }
                    function l(string $s): bool {
                        return substr($s, 0, 3) == "1000";
                    }
                    function m(string $s): bool {
                        return substr($s, 0, 3) != "1000";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'stringLengthCallsThatDoNotMeasureTheirFirstArgument' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");
                    /** @var string $enc */
                    $enc = getenv("Y");
                    /** @var array{string} $parts */
                    $parts = ["a"];

                    $a = mb_strlen(encoding: $enc, string: $s) > 0 ? $enc : "x";
                    $b = strlen(...$parts) > 0 ? $parts : ["x"];
                    $c = strlen(...) > 0;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'list{string}',
                    '$c===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'stringLengthInConditionMatchesANonEmptyReturnType' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function nonEmptyString(string $str): string {
                        return strlen($str) > 0 ? $str : "string";
                    }

                    /** @return non-empty-string */
                    function nonEmptyMbString(string $str): string {
                        return mb_strlen($str) > 0 ? $str : "string";
                    }',
            ],
            'stringLengthComparisonsThatKeepAPossiblyEmptyString' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");
                    /** @var int $n */
                    $n = 1;

                    $a = strlen($s) >= 0 ? $s : "x";
                    $b = strlen($s) < 2 ? $s : "x";
                    $c = strlen($s) !== 1 ? $s : "x";
                    $d = strlen($s) <= 3 ? $s : "x";
                    $e = strlen($s) > $n ? $s : "x";
                    $f = strlen($s) > -1 ? $s : "x";
                    $g = strlen(trim($s)) > 0 ? $s : "x";
                    $h = count([$s]) > 0 ? $s : "x";
                    $j = strlen($s) > 4 ? "x" : $s;
                    $l = strlen($s) === 3 ? "x" : $s;
                    $m = 3 == strlen($s) ? "x" : $s;
                    $o = strlen($s) >= 2 ? "x" : $s;
                    $t = strlen($s) == 1 ? "x" : $s;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                    '$c===' => 'string',
                    '$d===' => 'string',
                    '$e===' => 'string',
                    '$f===' => 'string',
                    '$g===' => 'string',
                    '$h===' => 'string',
                    '$j===' => 'string',
                    '$l===' => 'string',
                    '$m===' => 'string',
                    '$o===' => 'string',
                    '$t===' => 'string',
                ],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'stringLengthComparisonsThatImplyANonEmptyStringInOneBranch' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");

                    $i = strlen($s) > 4 ? $s : "x";
                    $k = strlen($s) === 3 ? $s : "x";
                    $p = strlen($s) != 1 ? "x" : $s;
                    $q = strlen($s) < 3 ? "x" : $s;
                    $r = strlen($s) <= 1 ? "x" : $s;',
                'assertions' => [
                    '$i===' => 'non-empty-string',
                    '$k===' => 'non-empty-string',
                    '$p===' => 'non-empty-string',
                    '$q===' => 'non-empty-string',
                    '$r===' => 'non-empty-string',
                ],
            ],
            'stringLengthOfZeroKeepsTheNullAndFalseOfALooseArgument' => [
                'code' => '<?php
                    function nullable(?string $s): void {
                        if (strlen($s) === 0) {
                            /** @psalm-check-type-exact $s = null|string */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $s = string|null */
                            echo 2;
                        }
                    }

                    function falsable(string|false $s): void {
                        if (mb_strlen($s) < 1) {
                            /** @psalm-check-type-exact $s = false|string */
                            echo 1;
                        }
                    }

                    function plain(string $s): void {
                        if (strlen($s) === 0) {
                            /** @psalm-check-type-exact $s = "" */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $s = non-empty-string */
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument', 'PossiblyFalseArgument'],
                'php_version' => '8.1',
            ],
            'stringLengthOfZeroAssertsAnEmptyString' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");

                    $a = strlen($s) === 0 ? $s : "x";
                    $b = strlen($s) === 0 ? "x" : $s;
                    $c = strlen($s) == 0 ? "x" : $s;
                    $d = strlen($s) <= 0 ? "x" : $s;
                    $e = strlen($s) < 1 ? "x" : $s;
                    $f = 0 === strlen($s) ? "x" : $s;
                    $g = 1 > strlen($s) ? "x" : $s;
                    $h = 0 >= strlen($s) ? "x" : $s;
                    $i = mb_strlen($s) === 0 ? "x" : $s;
                    $j = strlen($s) !== 0 ? "x" : $s;
                    $k = strlen($s) <= 0 ? $s : "x";
                    $l = strlen($s) < 1 ? $s : "x";',
                'assertions' => [
                    '$a===' => '\'\'|\'x\'',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$e===' => 'non-empty-string',
                    '$f===' => 'non-empty-string',
                    '$g===' => 'non-empty-string',
                    '$h===' => 'non-empty-string',
                    '$i===' => 'non-empty-string',
                    '$j===' => '\'\'|\'x\'',
                    '$k===' => '\'\'|\'x\'',
                    '$l===' => '\'\'|\'x\'',
                ],
            ],
            'stringLengthLargerThanZeroAssertsANonEmptyString' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");
                    /** @var array{k: string} $arr */
                    $arr = ["k" => ""];

                    $a = strlen($s) > 0 ? $s : "x";
                    $b = strlen($s) >= 1 ? $s : "x";
                    $c = strlen($s) !== 0 ? $s : "x";
                    $d = strlen($s) != 0 ? $s : "x";
                    $e = 0 < strlen($s) ? $s : "x";
                    $f = 1 <= strlen($s) ? $s : "x";
                    $g = mb_strlen($s) > 0 ? $s : "x";
                    $h = mb_strlen($s, "UTF-8") > 0 ? $s : "x";
                    $i = STRLEN($s) > 0 ? $s : "x";
                    $j = strlen($arr["k"]) > 0 ? $arr["k"] : "x";',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$e===' => 'non-empty-string',
                    '$f===' => 'non-empty-string',
                    '$g===' => 'non-empty-string',
                    '$h===' => 'non-empty-string',
                    '$i===' => 'non-empty-string',
                    '$j===' => 'non-empty-string',
                ],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'arithmeticOnATemplateBoundedByIntOrFloat' => [
                'code' => '<?php
                    /**
                     * @template TNumeric as int|float
                     * @param TNumeric $n
                     * @return float|int
                     */
                    function sum(int|float $n) {
                        return 0 + $n;
                    }

                    /**
                     * @template TNumeric as int|float
                     * @param TNumeric $n
                     * @return float
                     */
                    function multiplyByAFloat(int|float $n): float {
                        return $n * 2.5;
                    }

                    /**
                     * @template TNumeric as int|float
                     * @param TNumeric $n
                     * @return float
                     */
                    function subtractFromAFloat(int|float $n): float {
                        return 1.5 - $n;
                    }

                    /**
                     * @template TNumeric as int|float
                     * @param TNumeric $n
                     * @return int
                     */
                    function remainder(int|float $n): int {
                        return $n % 2;
                    }

                    /**
                     * @template A as int|float
                     * @template B as int|float
                     * @param A $a
                     * @param B $b
                     * @return float|int
                     */
                    function sumOfTwo(int|float $a, int|float $b) {
                        return $a + $b;
                    }

                    /**
                     * @template T as int
                     * @param T $n
                     * @return int
                     */
                    function addToAnInt(int $n): int {
                        return $n + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'nonNumericStringOrNullWithAnIntIsPossiblyInvalid' => [
                'code' => '<?php
                    function f(?string $s, int $i): void {
                        /** @psalm-suppress PossiblyNullOperand */
                        echo $s + $i;
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'moduloOfAPossibleOverflowIsAnInt' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPos(): int { return 1; }

                    function f(): int {
                        $s = getPos() + getPos();
                        return (int) ($s % 10);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'bitwiseAndOfAPossibleOverflowIsAnInt' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPos(): int { return 1; }

                    function f(): int {
                        $s = getPos() + getPos();
                        return (int) ($s & 0xff);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'chainedOperationWithoutOverflowIsAnInt' => [
                'code' => '<?php
                    /** @param int<1, 10> $p */
                    function f(int $p): int {
                        $t = $p - 1;
                        return (int) $t;
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'possiblyNullOperandShowsTheRefinedType' => [
                'code' => '<?php
                    /** @param non-empty-string|null $p */
                    function f(?string $p): string {
                        return $p . "x";
                    }',
                'error_message' => 'PossiblyNullOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Cannot concatenate with a possibly null non-empty-string|null',
            ],
            'unionOfATemplateKeyedArrayAndAShapeMayHaveTheKey' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @template K of array-key
                     * @param array<K, int> $arr
                     */
                    function b(array $arr): void {
                        $r = $arr + ["a" => "x"];
                        takesInt($r["a"]);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34 - Argument 1 of takesInt expects int, but \'x\'|int provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAVariableAssignedInTheRightOperandOfAndIsForgottenAfterTheIf' => [
                'code' => '<?php
                    /** @return array{a?: int} */
                    function g(): array {
                        return [];
                    }

                    function h(array $_x): bool {
                        return true;
                    }

                    function f(bool $c): int {
                        $x = g();
                        if (!isset($x["a"])) {
                            return 0;
                        }
                        if ($c && !h($x = g())) {
                            return 0;
                        }
                        return $x["a"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'comparisonOutsideTheDocblockBoundOfAParamOfAConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @param int<0, max> $count
                     * @return ($count is 1 ? string : list<string>)
                     */
                    function shift(int $count = 1) {
                        if ($count < 0) {
                            throw new InvalidArgumentException("bad");
                        }
                        return $count === 1 ? "a" : ["a"];
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'comparisonOutsideTheBoundOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int<0, 3>
                     * @param T $n
                     */
                    function f(int $n): void {
                        if ($n > 10) {
                            echo $n;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'interpolatedStringEndingInZeroIsNotNonFalsy' => [
                'code' => '<?php
                    /** @return non-falsy-string */
                    function foo(string $s) : string {
                        return "{$s}0";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'assignmentToSelfStaticPropertyForgetsTheNarrowingOfStaticOne' => [
                'code' => '<?php
                    interface Container {}

                    class Locator
                    {
                        /** @var Container|null */
                        protected static $container;

                        public static function getContainer(): Container
                        {
                            if (static::$container === null) {
                                throw new RuntimeException("not initialized");
                            }

                            self::$container = null;

                            return static::$container;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'staticPropertyOfStaticPassedByReferenceForgetsTheNarrowingOfSelfOne' => [
                'code' => '<?php
                    function clear(?string &$s): void {
                        $s = null;
                    }

                    class Holder
                    {
                        protected static ?string $value = null;

                        public static function get(): string
                        {
                            self::$value = "a";
                            clear(static::$value);

                            return self::$value;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'assignmentToStaticPropertyForgetsTheNarrowingOfAParentClassOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?string $value = null;
                    }

                    final class Child extends Base
                    {
                        public static function get(): string
                        {
                            Base::$value = "a";
                            static::$value = null;

                            return Base::$value;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'parentStaticPropertyTheClassRedeclaresIsNotTheSelfOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?int $count = null;
                    }

                    final class Child extends Base
                    {
                        public static ?int $count = null;

                        public function get(): int
                        {
                            self::$count = 5;

                            return parent::$count;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'parentStaticPropertyOfATraitBothClassesUseIsNotTheSelfOne' => [
                'code' => '<?php
                    trait T
                    {
                        public static ?int $count = null;
                    }

                    class Base
                    {
                        use T;
                    }

                    final class Child extends Base
                    {
                        use T;

                        public static function get(): int
                        {
                            self::$count = 5;

                            return parent::$count;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'parentStaticPropertyInheritedFromAGrandparentIsNotTheSelfOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?int $count = null;
                    }

                    class Middle extends Base {}

                    final class Child extends Middle
                    {
                        public static ?int $count = null;

                        public static function get(): int
                        {
                            self::$count = 5;

                            return parent::$count;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'selfStaticPropertyTheClassRedeclaresIsNotTheParentOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?int $count = null;
                    }

                    final class Child extends Base
                    {
                        public static ?int $count = null;

                        public function get(): int
                        {
                            parent::$count = 5;

                            return self::$count;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'assignmentToStaticPropertyForgetsTheNarrowingOfAChildClassOne' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?string $value = null;

                        public static function get(): string
                        {
                            Child::$value = "a";
                            static::$value = null;

                            return Child::$value;
                        }
                    }

                    final class Child extends Base {}',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'assignmentToStaticPropertyForgetsTheNarrowingOfASiblingClassOne' => [
                'code' => '<?php
                    abstract class Base
                    {
                        public static ?string $value = null;
                    }

                    final class Left extends Base
                    {
                        public static function get(): string
                        {
                            Right::$value = "a";
                            static::$value = null;

                            return Right::$value;
                        }
                    }

                    final class Right extends Base {}',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'assignmentToStaticPropertyForgetsTheNarrowingOfAChildPropertyStaticMayBe' => [
                'code' => '<?php
                    class Base
                    {
                        public static ?string $value = null;

                        public static function get(): string
                        {
                            Child::$value = "a";
                            static::$value = null;

                            return Child::$value;
                        }
                    }

                    final class Child extends Base
                    {
                        public static ?string $value = null;
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'bcMathNumberPlusNonNumericString' => [
                'code' => '<?php
                    namespace BcMath {
                        final class Number {
                            public function __construct(string $number) {}
                        }
                    }

                    namespace {
                        $a = new \\BcMath\\Number("2");
                        $b = $a + "abc";
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - Cannot add BcMath\\Number to',
            ],
            'bcMathNumberPlusFloat' => [
                'code' => '<?php
                    namespace BcMath {
                        final class Number {
                            public function __construct(string $number) {}
                        }
                    }

                    namespace {
                        $a = new \\BcMath\\Number("2");
                        $b = $a + 0.5;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - Cannot add BcMath\\Number to float',
            ],
            'shiftLeftByANegativeNumber' => [
                'code' => '<?php
                    $a = 1 << -1;
                    echo $a;',
                'error_message' => 'NoValue',
            ],
            'shiftRightByANegativeNumber' => [
                'code' => '<?php
                    $a = 1 >> -2;
                    echo $a;',
                'error_message' => 'NoValue',
            ],
            'moduloOfANonLiteralByZeroIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n % 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'divisionOfANonLiteralByZeroIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n / 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'divisionOfAFloatByAFloatZeroIsNever' => [
                'code' => '<?php
                    function f(float $x): void {
                        $a = $x / 0.0;
                    }',
                'error_message' => 'NoValue',
            ],
            'compoundModuloByZeroIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $n %= 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'moduloByAFractionThatIsZeroAsAnIntIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n % 0.5;
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['ImplicitFloatToIntCast'],
            ],
            'moduloOfAnIntOrStringByZeroIsNever' => [
                'code' => '<?php
                    function f(int|string $u): void {
                        $a = $u % 0;
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['PossiblyInvalidOperand'],
                'php_version' => '8.0',
            ],
            'castOfABitwiseOperationOfIntsIsRedundant' => [
                'code' => '<?php
                    function f(int $a, int $b): int {
                        return (int) ($a | $b);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'castOfAShiftIsRedundant' => [
                'code' => '<?php
                    function f(int $a): int {
                        return (int) ($a >> 3);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'castOfAModuloOfIntsIsRedundant' => [
                'code' => '<?php
                    function f(int $a, int $b): int {
                        return (int) ($a % $b);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'castOfAModuloByAnUnboundedRangeIsRedundant' => [
                'code' => '<?php
                    /** @param int<1, max> $b */
                    function f(int $a, int $b): int {
                        return (int) ($a % $b);
                    }',
                'error_message' => 'RedundantCast',
            ],
            'divisionByALiteralZeroStringIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n / "0";
                    }',
                'error_message' => 'NoValue',
            ],
            'moduloOfANumericStringByZeroIsNever' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function f(string $s): void {
                        $a = $s % 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'divisionOfANumericStringByZeroIsNever' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function f(string $s): void {
                        $a = $s / 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'compoundDivisionByZeroIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $n /= 0;
                    }',
                'error_message' => 'NoValue',
            ],
            'divisionByAZeroIntRangeIsNever' => [
                'code' => '<?php
                    /** @param int<0, 0> $z */
                    function f(int $n, int $z): void {
                        $a = $n / $z;
                    }',
                'error_message' => 'NoValue',
            ],
            'variableABranchOfATernaryReassignsIsNoLongerRuledOutByItsCondition' => [
                'code' => '<?php
                    function maybe(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(?string $a, ?string $b): int {
                        ($a !== null || $b !== null) ? ($a = maybe()) : throw new RuntimeException();

                        return $a === null ? strlen($b) : 1;
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'whatOneBranchOfATernaryKnowsIsNotKnownAfterIt' => [
                'code' => '<?php
                    final class O {
                        public ?string $s = null;
                    }

                    /** @psalm-assert !null $x */
                    function notNull(?string $x): void {
                        if ($x === null) {
                            throw new RuntimeException();
                        }
                    }

                    function f(O $o): int {
                        rand(0, 1) ? notNull($o->s) : 1;

                        return strlen($o->s);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableABranchOfATernaryDefinesIsPossiblyUndefinedOnceTheConditionChanged' => [
                'code' => '<?php
                    function f(bool $c): int {
                        $c ? ($x = 1) : 2;
                        $c = (bool) rand(0, 1);

                        return $c ? $x : 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableTheOtherBranchOfATernaryReassignsTheConditionOfIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(bool $c): int {
                        $c ? ($x = 1) : ($c = (bool) rand(0, 1));

                        return $c ? $x : 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetOnlyCheckedByATernaryIsStillPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{k: array{l?: int|string}} $a */
                    function f(array $a): void {
                        is_int($a["k"]["l"] ?? null) ? 1 : 2;

                        echo $a["k"]["l"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'divisionByAUnionOfZerosIsNever' => [
                'code' => '<?php
                    function f(int $n, bool $b): void {
                        $z = $b ? 0 : 0.0;
                        $a = $n / $z;
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftLeftOfANonLiteralByANegativeNumberIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n << -1;
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftRightOfANonLiteralByANegativeNumberIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n >> -1;
                    }',
                'error_message' => 'NoValue',
            ],
            'compoundShiftByANegativeNumberIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $n <<= -1;
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftByANegativeIntRangeIsNever' => [
                'code' => '<?php
                    function f(int $n, int $b): void {
                        if ($b < 0) {
                            $a = $n << $b;
                        }
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftOfAnIntRangeByANegativeIntRangeIsNever' => [
                'code' => '<?php
                    /** @param int<0, 5> $n
                     *  @param int<-3, -1> $b */
                    function f(int $n, int $b): void {
                        $a = $n >> $b;
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftByAUnionOfNegativeNumbersIsNever' => [
                'code' => '<?php
                    function f(int $n, bool $b): void {
                        $s = $b ? -1 : -2;
                        $a = $n << $s;
                    }',
                'error_message' => 'NoValue',
            ],
            'shiftByANegativeFloatIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = $n << -1.5;
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['ImplicitFloatToIntCast'],
            ],
            'intdivByZeroIsNever' => [
                'code' => '<?php
                    function f(int $n): void {
                        $a = intdiv($n, 0);
                    }',
                'error_message' => 'NoValue',
            ],
            'intdivByAVariableComparedToZeroIsNever' => [
                'code' => '<?php
                    function f(int $n, int $b): void {
                        if ($b === 0) {
                            $a = intdiv($n, $b);
                        }
                    }',
                'error_message' => 'NoValue',
            ],
            'moduloOfABigFloatLiteralByZeroIsNever' => [
                'code' => '<?php
                    $a = 1e30 % 0;',
                'error_message' => 'NoValue',
                'error_levels' => ['ImplicitFloatToIntCast'],
            ],

            'moduloOfNotANumberByAFractionIsNever' => [
                'code' => '<?php
                    $a = NAN % 0.5;',
                'error_message' => 'NoValue',
                'error_levels' => ['ImplicitFloatToIntCast'],
            ],

            'badAddition' => [
                'code' => '<?php
                    $a = "b" + 5;',
                'error_message' => 'InvalidOperand',
            ],
            'shiftLeftByANegativeLiteralThrows' => [
                'code' => '<?php
                    $a = 1 << -1;',
                'error_message' => 'NoValue',
            ],
            'shiftRightByANegativeLiteralThrows' => [
                'code' => '<?php
                    $a = 8 >> -2;',
                'error_message' => 'NoValue',
            ],
            'addArrayToNumber' => [
                'code' => '<?php
                    $a = [1] + 1;',
                'error_message' => 'InvalidOperand',
            ],
            'arrayUnionWithWhatADocblockRulesOutHasNoValue' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function plus($list): void {
                        if (!is_array($list)) {
                            $sum = $list + [1];
                        }
                    }',
                'error_message' => 'NoValueGivenDocblockType',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'moduloByZeroOfWhatADocblockRulesOutHasNoValue' => [
                'code' => '<?php
                    /** @param int $value */
                    function modulo($value): void {
                        if (!is_int($value)) {
                            $rest = $value % 0;
                        }
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'moduloByAZeroKeyOfATemplateOfWhatADocblockRulesOutHasNoValue' => [
                'code' => '<?php
                    /**
                     * @template T of array<0, int>
                     * @param int $value
                     * @param key-of<T> $key
                     */
                    function modulo($value, $key): void {
                        if (!is_int($value)) {
                            $rest = $value % $key;
                        }
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'concatenateNegativeIntRightSideIsNotNumeric' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $bar
                     * @return int
                     */
                    function foo(string $bar): int
                    {
                        return (int) $bar;
                    }

                    foo(foo("123") . foo("-456"));
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'concatOfManyPossiblyFalsyLiteralsIsNotNonFalsy' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function takesNonFalsy(string $s): void {}

                    /**
                     * @param ""|"0"|"1"|"2"|"3"|"4"|"5"|"6"|"7" $a
                     * @param ""|"a"|"b"|"c"|"d"|"e"|"f"|"g"|"h" $b
                     */
                    function f(string $a, string $b): void {
                        takesNonFalsy($a . $b);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:39'
                    . ' - Argument 1 of takesNonFalsy expects non-falsy-string, but parent type literal-string provided',
            ],
            'concatOfManyNonFalsyLiteralsIsAlwaysTruthy' => [
                'code' => '<?php
                    /**
                     * @param "Mon"|"Tue"|"Wed"|"Thu"|"Fri"|"Sat"|"Sun" $day
                     * @param "Jan"|"Feb"|"Mar"|"Apr"|"May"|"Jun"|"Jul"|"Aug"|"Sep"|"Oct"|"Nov"|"Dec" $month
                     */
                    function f(string $day, string $month): bool {
                        $date = $day . " " . $month;
                        if ($date) {
                            return true;
                        }
                        return false;
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'additionWithClassInWeakMode' => [
                'code' => '<?php
                    $a = "hi" + (new stdClass);',
                'error_message' => 'InvalidOperand',
            ],
            'arrayAddedToTheItemAnAppendDoesNotRead' => [
                'code' => '<?php
                    $a = [[1]];
                    $a[] += [2];',
                'error_message' => 'InvalidOperand',
            ],
            'appendWithACompoundAssignmentReadsAnObject' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int|null, mixed> */
                    final class Box implements ArrayAccess {
                        public function offsetExists($offset): bool { return true; }
                        public function offsetGet($offset): stdClass { return new stdClass; }
                        public function offsetSet($offset, $value): void {}
                        public function offsetUnset($offset): void {}
                    }

                    final class A {
                        public function __construct(private Box $box) {}

                        public function add(): void {
                            $this->box[] += 1;
                        }
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendWithACompoundAssignmentReadsThePropertyOfAnotherObject' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int|null, mixed> */
                    final class Box implements ArrayAccess {
                        public function offsetExists($offset): bool { return true; }
                        public function offsetGet($offset): stdClass { return new stdClass; }
                        public function offsetSet($offset, $value): void {}
                        public function offsetUnset($offset): void {}
                    }

                    final class Holder {
                        public function __construct(public Box $box) {}
                    }

                    function add(Holder $holder): void {
                        $holder->box[] += 1;
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendWithACompoundAssignmentReadsAnObjectOfAnArray' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int|null, mixed> */
                    final class Box implements ArrayAccess {
                        public function offsetExists($offset): bool { return true; }
                        public function offsetGet($offset): stdClass { return new stdClass; }
                        public function offsetSet($offset, $value): void {}
                        public function offsetUnset($offset): void {}
                    }

                    /** @param array{Box} $boxes */
                    function add(array $boxes): void {
                        $boxes[0][] += 1;
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendWithACompoundAssignmentToAnUninitializedProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private array $list;

                        public function __construct() {
                            $this->list[] .= "a";
                            echo count($this->list);
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendWithACompoundAssignmentReadsWhatMayBeAnObject' => [
                'code' => '<?php
                    /** @param mixed $box */
                    function add($box): void {
                        $box[] += 1;
                    }',
                'error_message' => 'MixedArrayAccess',
            ],
            'arrayKeyOperandIsOnlyPossiblyInvalid' => [
                'code' => '<?php
                    final class H {
                        private int $logged = 0;

                        /** @param array-key $k */
                        public function direct($k): void {
                            $this->logged |= $k;
                        }
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:46 - Cannot perform a numeric operation with a non-numeric type string',
            ],
            'arrayKeyOperandOfAnArithmeticOperatorIsOnlyPossiblyInvalid' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function f($k): void {
                        echo 1 + $k;
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:34 - Cannot perform a numeric operation with a non-numeric type string',
            ],
            'possiblyInvalidOperand' => [
                'code' => '<?php
                    $b = rand(0, 1) ? [] : 4;
                    echo $b + 5;',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'invalidUnaryMinusOnArray' => [
                'code' => '<?php
                    function negate(array $value): void {
                        $result = -$value;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:35 - Cannot perform unary - with a non-numeric type array<array-key, mixed',
            ],
            'invalidUnaryPlusOnArray' => [
                'code' => '<?php
                    $result = +[1];',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:31 - Cannot perform unary + with a non-numeric type list{1',
            ],
            'invalidUnaryMinusOnResource' => [
                'code' => '<?php
                    /** @param resource $value */
                    function negate($value): void {
                        $result = -$value;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:35 - Cannot perform unary - with a non-numeric type resource',
            ],
            'invalidUnaryPlusOnClosedResource' => [
                'code' => '<?php
                    /** @param closed-resource $value */
                    function positive($value): void {
                        $result = +$value;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:35 - Cannot perform unary + with a non-numeric type closed-resource',
            ],
            'invalidUnaryMinusOnObject' => [
                'code' => '<?php
                    function negate(stdClass $value): void {
                        $result = -$value;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:35 - Cannot perform unary - with a non-numeric type stdClass',
            ],
            'invalidUnaryMinusOnArrayBoundTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $value
                     */
                    function negate($value): void {
                        $result = -$value;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:35 - Cannot perform unary - with a non-numeric type array<array-key, mixed',
            ],
            'invalidUnaryMinusOnClassStringMap' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string-map<T, T> $map
                     */
                    function negate(array $map): void {
                        $result = -$map;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:35 - Cannot perform unary - with a non-numeric type class-string-map<',
            ],
            'invalidUnaryMinusOnObjectOfAUserClass' => [
                'code' => '<?php
                    class Money {
                        public int $amount = 5;
                    }

                    $result = -new Money();',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:31 - Cannot perform unary - with a non-numeric type Money',
            ],
            'invalidUnaryMinusOnObjectOfAChildUserClass' => [
                'code' => '<?php
                    class Money {
                        public int $amount = 5;
                    }

                    final class Euro extends Money {}

                    $result = -new Euro();',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:31 - Cannot perform unary - with a non-numeric type Euro',
            ],
            'bitwiseOperationOfAnIntOrStringWithAnIntOrStringIsPossiblyInvalid' => [
                'code' => '<?php
                    function f(int|string $a, int|string $b): void {
                        echo $a & $b;
                    }',
                'error_message' => 'PossiblyInvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyInvalidConcat' => [
                'code' => '<?php
                    $b = rand(0, 1) ? [] : "hello";
                    echo $b . "goodbye";',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'invalidGMPOperation' => [
                'code' => '<?php
                    $a = gmp_init(2);
                    $b = "a" + $a;',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot add GMP to non-numeric type',
            ],
            'stringIncrement' => [
                'code' => '<?php
                    $a = "hello";
                    $a++;',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Incrementing a non-numeric string is deprecated since PHP 8.5, use str_increment() instead',
            ],
            'incrementOfAnItemOfAnEmptyArrayOutsideALoopIsAnEmptyArrayAccess' => [
                'code' => '<?php
                    function f(): void {
                        $counts = [];
                        $counts["a"]++;
                    }',
                'error_message' => 'EmptyArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'stringIncrementOnPhp85' => [
                'code' => '<?php
                    function next_id(string $id): string {
                        return ++$id;
                    }',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34 - Incrementing a non-numeric string is deprecated since PHP 8.5, use str_increment() instead',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'incrementingAnEmptyString' => [
                'code' => '<?php
                    $a = "";
                    $a++;',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Incrementing an empty string is deprecated since PHP 8.3',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'incrementingANonAlphanumericString' => [
                'code' => '<?php
                    $a = "a-1";
                    $a++;',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Incrementing a non-alphanumeric string is deprecated since PHP 8.3',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'bitwiseOperationOfAnIntAndAStringThatMayNotBeNumericIsPossiblyInvalid' => [
                'code' => '<?php
                    function f(int|string $a, int|string $b): void {
                        echo $a & $b;
                    }',
                'error_message' => 'PossiblyInvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'incrementOfANumericStringOffsetMakesItANumber' => [
                'code' => '<?php
                    /**
                     * @param array<string, numeric-string> $a
                     * @return array<string, numeric-string>
                     */
                    function bump(array $a): array {
                        $a["k"]++;
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'incrementOfAStringPropertyAssignsANumber' => [
                'code' => '<?php
                    final class Counter {
                        /** @var numeric-string */
                        public string $n = "1";

                        public function bump(): void {
                            $this->n++;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'postIncrementOfANumericStringIsNotANumber' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $next
                     * @return int|float
                     */
                    function takeIdAsNumber(string $next) {
                        return $next++;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'decrementingAnEmptyString' => [
                'code' => '<?php
                    $a = "";
                    $a--;',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Decrementing an empty string is deprecated since PHP 8.3',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'decrementingANonNumericString' => [
                'code' => '<?php
                    $a = "abc";
                    --$a;',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:23 - Decrementing a non-numeric string is deprecated since PHP 8.3, as it has no effect',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'decrementingAString' => [
                'code' => '<?php
                    function previous(string $id): void {
                        $id--;
                    }',
                'error_message' => 'StringIncrement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Decrementing a non-numeric string is deprecated since PHP 8.3, as it has no effect',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'numericStringIncrementOfAnArrayItemChangesTheArray' => [
                'code' => '<?php
                    /**
                     * @param array{views: numeric-string} $row
                     * @return array{views: numeric-string}
                     */
                    function bump(array $row): array {
                        $row["views"]++;
                        return $row;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'numericStringIncrementOfAPropertyChecksItsType' => [
                'code' => '<?php
                    final class Counter {
                        /** @var numeric-string */
                        public string $views = "0";

                        public function bump(): void {
                            $this->views++;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'numericStringIncrementOfAStaticPropertyChecksItsType' => [
                'code' => '<?php
                    final class Counter {
                        /** @var numeric-string */
                        public static string $views = "0";
                    }

                    Counter::$views++;',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21',
            ],
            'falseIncrement' => [
                'code' => '<?php
                    $a = false;
                    $a++;',
                'error_message' => 'FalseOperand',
            ],
            'incrementOfABoolIsNotAnInt' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidOperand */
                    function increment(bool $flag): int {
                        $flag++;
                        return $flag;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'trueIncrement' => [
                'code' => '<?php
                    $a = true;
                    $a++;',
                'error_message' => 'InvalidOperand',
            ],
            'possiblyDivByZero' => [
                'code' => '<?php
                    $a = 5 / (rand(0, 1) ? 2 : null);',
                'error_message' => 'PossiblyNullOperand',
            ],
            'invalidExponent' => [
                'code' => '<?php
                    $a = "x" ^ 1;',
                'error_message' => 'InvalidOperand',
            ],
            'bitwiseOrWithAFloatOnTheLeft' => [
                'code' => '<?php
                    $f = 1.5;
                    $i = 1;
                    echo $f | $i;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseAndWithAFloatOnTheRight' => [
                'code' => '<?php
                    $f = 1.5;
                    $i = 1;
                    echo $i & $f;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseXorWithAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    $i = 1;
                    echo $f ^ $i;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'shiftLeftOfAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    echo $f << 1;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'shiftRightByAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    echo 1 >> $f;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseNotOfAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    echo ~$f;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseNotOfAScalarMayBeOfABool' => [
                'code' => '<?php
                    /** @param scalar $s */
                    function f($s): void {
                        echo ~$s;
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:30 - Cannot negate a non-numeric non-string type bool',
            ],
            'bitwiseOrWithAFractionalLiteral' => [
                'code' => '<?php
                    echo 1.5 | 1;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseAssignmentWithAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    $x = 1;
                    $x |= $f;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'shiftAssignmentWithAFloat' => [
                'code' => '<?php
                    $f = 1.5;
                    $x = 1;
                    $x <<= $f;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseNotOfAFractionalLiteral' => [
                'code' => '<?php
                    echo ~1.5;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseAndWithAFractionalLiteralOrAnInt' => [
                'code' => '<?php
                    /** @var 1.5|1 $n */
                    $n = 1;
                    echo $n & 1;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'moduloOfAFractionalLiteral' => [
                'code' => '<?php
                    echo 5.5 % 2;',
                'error_message' => 'ImplicitFloatToIntCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - '
                    . 'Left operand of a modulo operation is converted to an int',
            ],
            'moduloByAFloat' => [
                'code' => '<?php
                    $f = 2.5;
                    echo 7 % $f;',
                'error_message' => 'ImplicitFloatToIntCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30 - '
                    . 'Right operand of a modulo operation is converted to an int',
            ],
            'moduloAssignmentWithAFloat' => [
                'code' => '<?php
                    $x = 7;
                    $x %= 1.5;',
                'error_message' => 'ImplicitFloatToIntCast',
            ],
            'bitwiseOrInALoopNeverSetsAFlagItDoesNotOr' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $flags = 0;
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $flags |= 1;
                            } else {
                                $flags |= 2;
                            }
                        }
                        if (($flags & 4) === 4) {}
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
            ],
            'invalidBitwiseOr' => [
                'code' => '<?php
                    $a = "x" | new stdClass;',
                'error_message' => 'InvalidOperand',
            ],
            'invalidBitwiseNot' => [
                'code' => '<?php
                    $a = ~new stdClass;',
                'error_message' => 'InvalidOperand',
            ],
            'possiblyInvalidOperandBetweenAnIntOrStringAndAnIntRange' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function f($x, string $s): void {
                        $_r = $x + strlen($s);
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'possiblyInvalidOperandBetweenARangeOrStringAndARange' => [
                'code' => '<?php
                    /** @param int<0, max>|string $x */
                    function f($x, string $s): void {
                        $_r = $x + strlen($s);
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'possiblyInvalidOperandBetweenABoundedRangeOrStringAndARange' => [
                'code' => '<?php
                    /** @param int<0, 5>|string $x */
                    function g($x): void {
                        $_r = $x * rand(1, 3);
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'possiblyInvalidOperandOfAShiftLeftInALoop' => [
                'code' => '<?php
                    /** @param int<1, max>|array $x */
                    function f($x): void {
                        for ($n = 1; $n < 5; $n++) {
                            $_r = $x << $n;
                        }
                    }',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'possiblyInvalidOperandOfAShiftLeftInALoopReportsTheStringPart' => [
                'code' => '<?php
                    /** @param array|string $x */
                    function f($x): void {
                        for ($n = 1; $n < 5; $n++) {
                            $_r = $x << $n;
                        }
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:35 - Cannot perform a numeric operation with a non-numeric type string',
            ],
            'possiblyInvalidOperandOfAShiftLeftInALoopReportsTheObjectPart' => [
                'code' => '<?php
                    /** @param array|stdClass $x */
                    function f($x): void {
                        for ($n = 1; $n < 5; $n++) {
                            $_r = $x << $n;
                        }
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:35 - Cannot perform a numeric operation with a non-numeric type stdClass',
            ],
            'invalidOperandBetweenAStringAndAnIntRange' => [
                'code' => '<?php
                    function f(string $x, string $s): void {
                        $_r = $x + strlen($s);
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31',
            ],
            'possiblyInvalidBitwiseNot' => [
                'code' => '<?php
                    $a = ~(rand(0, 1) ? 2 : null);',
                'error_message' => 'PossiblyInvalidOperand',
            ],
            'possiblyInvalidBitwiseNotOfMixedOrArray' => [
                'code' => '<?php
                    function f(mixed $m, bool $b): void {
                        if ($b) {
                            $m = [];
                        }

                        $_a = ~$m;
                    }',
                'error_message' => 'PossiblyInvalidOperand',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'possiblyInvalidBitwiseNotOfUnboundedTemplateOrArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|array $m
                     */
                    function f($m): void {
                        $_a = ~$m;
                    }',
                'error_message' => 'PossiblyInvalidOperand',
                'error_levels' => ['MixedAssignment'],
            ],
            'invalidBooleanBitwiseNot' => [
                'code' => '<?php
                    $a = ~true;',
                'error_message' => 'InvalidOperand',
            ],
            'codeAfterAWhileWhoseConditionIsFirstTrueIsReached' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function find(array $names): int
                    {
                        $i = 3;

                        while ($i > 0) {
                            if (isset($names[$i])) {
                                return $i;
                            }

                            $i--;
                        }

                        return "none";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'codeAfterADoWhoseConditionIsFirstTrueIsReached' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function find(array $names): int
                    {
                        $i = 3;

                        do {
                            if (isset($names[$i])) {
                                return $i;
                            }

                            $i--;
                        } while ($i > 0);

                        return "none";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'substrImpossible' => [
                'code' => '<?php
                    class HelloWorld
                    {
                        public function sayHello(string $s): void
                        {
                            if (substr($s, 0, 3) === "abcdef") {}
                        }
                    }',
                    'error_message' => 'TypeDoesNotContainType',
            ],
            'substrImportedUnderAnotherNameImpossible' => [
                'code' => '<?php
                    namespace App;

                    use function substr as part;

                    function f(string $s): bool {
                        return part($s, 0, 2) === "abc";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'qualifiedSubstrImpossible' => [
                'code' => '<?php
                    namespace App;

                    function f(string $s): bool {
                        return \substr($s, 0, 2) === "abc";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'substrUnionOfLongerLiteralsImpossible' => [
                'code' => '<?php
                    function f(string $s, bool $b): bool {
                        $l = $b ? "abcd" : "abcdef";
                        return substr($s, 0, 3) === $l;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'substrNamedLengthShorterThanLiteralImpossible' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return substr(length: 2, offset: 5, string: $s) === "abcd";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'substrNegativeOffsetLongerLiteralRedundant' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return substr($s, -3) !== "abcd";
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'undefinedVariableStartingALongConcatenation' => [
                'code' => '<?php
                    function f(string $s): string {
                        return $undefined' . str_repeat(' . $s', 110) . ';
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'literalConcatWithStringCreatesString' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s2
                     * @return literal-string
                     */
                    function foo(string $s1, string $s2): string {
                        return $s1 . $s2;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'encapsedConcatWithStringCreatesString' => [
                'code' => '<?php
                    /**
                     * @param  literal-string $s2
                     * @return literal-string
                     */
                    function foo(string $s1, string $s2): string {
                        return "hello $s1 $s2";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'stringLengthWithoutArguments' => [
                'code' => '<?php
                    echo strlen() > 0;',
                'error_message' => 'TooFewArguments',
            ],
            'arithmeticOnATemplateBoundedByAStringIsStillMixed' => [
                'code' => '<?php
                    /**
                     * @template T as int|string
                     * @param T $n
                     */
                    function f(int|string $n): void {
                        echo 1 + $n;
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'concatOfAMixedAndAnObjectWithoutToString' => [
                'code' => '<?php
                    final class Cart {}

                    /** @param array<string, mixed> $row */
                    function f(array $row, Cart $cart): string {
                        return $row["label"] . $cart;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:48 - Cannot concatenate with a Cart',
                'error_levels' => ['MixedOperand'],
            ],
            'interpolatedMixedValue' => [
                'code' => '<?php
                    function greet(mixed $name): string {
                        return "hello {$name} world";
                    }',
                'error_message' => 'MixedOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:40 - Interpolated value cannot be mixed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'interpolatedMixedArrayItemInAHeredoc' => [
                'code' => '<?php
                    /** @param array<string, mixed> $row */
                    function label(array $row): string {
                        return <<<TXT
                            label: {$row["label"]}
                            TXT;
                    }',
                'error_message' => 'Interpolated value cannot be mixed',
            ],
            'interpolatedTemplateWithoutABound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     */
                    function show($value): string {
                        return "value: $value";
                    }',
                'error_message' => 'Interpolated value cannot be a non-string template param',
            ],
            'interpolatedTemplateBoundByATemplateWithoutABound' => [
                'code' => '<?php
                    /**
                     * @template U
                     * @template T of U
                     * @param T $t
                     */
                    function show($t): string {
                        return "a{$t}";
                    }',
                'error_message' => 'MixedOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:35 - Interpolated value cannot be a non-string template param',
            ],
            'concatOfAnArrayAndAMixed' => [
                'code' => '<?php
                    /**
                     * @param list<string> $items
                     */
                    function f(array $items, mixed $label): string {
                        return $items . $label;
                    }',
                'error_message' => 'InvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Cannot concatenate with a list<string',
                'error_levels' => ['MixedOperand'],
                'php_version' => '8.0',
            ],
            'concatOfAMixedAndNull' => [
                'code' => '<?php
                    function f(mixed $label): string {
                        return $label . null;
                    }',
                'error_message' => 'NullOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - Cannot concatenate with a null',
                'error_levels' => ['MixedOperand'],
                'php_version' => '8.0',
            ],
            'concatOfAMixedAndAnObjectWithAnImpureToStringInAPureFunction' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        public function __toString(): string {
                            $this->n++;
                            return (string) $this->n;
                        }
                    }

                    /** @psalm-pure */
                    function f(mixed $label, Counter $c): string {
                        return $label . $c;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:41',
                'error_levels' => ['MixedOperand'],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testBcMathNumberOperations(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                $a = new \BcMath\Number("2");
                $b = new \BcMath\Number("4");
                $c = $a + $b;
                $d = $a - 1;
                $e = 2 * $b;
                $f = $a / "3";
                $g = $a % $b;
                $h = $a ** 2;
                $i = -$a;
                $j = +$a;',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $actual_vars = [];
        foreach (['$c', '$d', '$e', '$f', '$g', '$h', '$i', '$j'] as $var) {
            $actual_vars[$var] = (string) $context->vars_in_scope[$var];
        }

        $this->assertSame(
            ['$c' => 'BcMath\\Number', '$d' => 'BcMath\\Number', '$e' => 'BcMath\\Number',
                '$f' => 'BcMath\\Number', '$g' => 'BcMath\\Number', '$h' => 'BcMath\\Number',
                '$i' => 'BcMath\\Number', '$j' => 'BcMath\\Number'],
            $actual_vars,
        );
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function sort;
use function sprintf;
use function str_starts_with;
use function strpos;
use function substr;

use const DIRECTORY_SEPARATOR;

final class RedundantConditionTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function redundantOperandsOfAnAndProvider(): iterable
    {
        $header = '<?php
                /**
                 * @param int<0, 10> $num
                 * @param string $col_type
                 * @param object $object
                 */
                function f(int $num, $col_type, string $other, $object, string $method, bool $c): int {
                    ';
        $footer = '
                    return 0;
                }';

        yield 'parenthesised operands' => [
            $header . 'if (($num <= 20) && ($num >= 0)) {return 1;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($num <= 20) && ($num >= 0)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
            ],
        ];
        yield 'parenthesised left operand' => [
            $header . 'if (($num <= 20) && $num >= 0) {return 1;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($num <= 20) && $num >= 0] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
            ],
        ];
        yield 'parenthesised right operand' => [
            $header . 'if ($num <= 20 && ($num >= 0)) {return 1;}' . $footer,
            [
                '[$num <= 20 && ($num >= 0)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
            ],
        ];
        yield 'operands without parentheses' => [
            $header . 'if ($num <= 20 && $num >= 0) {return 1;}' . $footer,
            [
                '[$num <= 20 && $num >= 0] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
            ],
        ];
        yield 'only the left operand is redundant' => [
            $header . 'if (($num <= 20) && ($num >= 5)) {return 1;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
            ],
        ];
        yield 'three parenthesised operands' => [
            $header . 'if (($num <= 20) && ($num >= 0) && ($num < 30)) {return 1;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($num <= 20) && ($num >= 0) && ($num < 30)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always < 30',
                '[($num <= 20) && ($num >= 0)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
            ],
        ];
        yield 'parenthesised operands of an && on the right' => [
            $header . 'if ($c && (($num <= 20) && ($num >= 0))) {return 1;}' . $footer,
            [
                '[$c && (($num <= 20) && ($num >= 0))] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
            ],
        ];
        yield 'parenthesised operands of an && on the right of the left operand' => [
            $header . 'if (($c && (($num <= 20) && ($num >= 0))) && ($num < 30)) {return 1;}' . $footer,
            [
                '[$c && (($num <= 20) && ($num >= 0))] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($c && (($num <= 20) && ($num >= 0))) && ($num < 30)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always < 30',
            ],
        ];
        yield 'an operand before them that narrows the same variable' => [
            $header . 'if (($num > 5) && (($num <= 20) && ($num >= 0))) {return 1;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<6, 10> for $num is always <= 20',
                '[($num > 5) && (($num <= 20) && ($num >= 0))] RedundantConditionGivenDocblockType Docblock-defined type int<6, 10> for $num is always >= 0',
            ],
        ];
        yield 'isset of a property checked before' => [
            '<?php
                final class E {
                    private array $values;
                    private string $fqcn;

                    public function __construct(array $values, string $fqcn) {
                        if (rand(0, 1)) {
                            $this->values = $values;
                        } else {
                            $this->fqcn = $fqcn;
                        }
                    }

                    public function f(): int {
                        if (!isset($this->values) && !isset($this->fqcn)) {
                            return 0;
                        }

                        if (isset($this->values) && isset($this->fqcn)) {
                            return 1;
                        }

                        return 2;
                    }
                }',
            [
                '[!isset($this->values) && !isset($this->fqcn)] RedundantPropertyInitializationCheck Property $this->fqcn with type string should already be set in the constructor',
                '[!isset($this->values)] RedundantPropertyInitializationCheck Property $this->values with type array<array-key, mixed> should already be set in the constructor',
                '[isset($this->values) && isset($this->fqcn)] RedundantPropertyInitializationCheck Property $this->fqcn with type string should already be set in the constructor',
                '[isset($this->values)] RedundantPropertyInitializationCheck Property $this->values with type array<array-key, mixed> should already be set in the constructor',
            ],
        ];
        yield 'comparison with null' => [
            $header . 'if ((null !== $col_type) && ($other !== $col_type)) {return 1;}' . $footer,
            [
                '[null !== $col_type] RedundantConditionGivenDocblockType Docblock-defined type string can never be null',
            ],
        ];
        yield 'or in parentheses' => [
            $header . 'if ((is_object($object) || class_exists($object)) && method_exists($object, $method)) {return 1;}'
                . $footer,
            [
                '[is_object($object)] RedundantConditionGivenDocblockType Docblock-defined type object for $object is always object',
            ],
        ];
        yield 'elseif' => [
            $header . 'if ($c) {return 1;} elseif (($num <= 20) && ($num >= 0)) {return 2;}' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($num <= 20) && ($num >= 0)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
            ],
        ];
        yield 'ternary' => [
            $header . 'return (($num <= 20) && ($num >= 0)) ? 1 : 2;' . $footer,
            [
                '[$num <= 20] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always <= 20',
                '[($num <= 20) && ($num >= 0)] RedundantConditionGivenDocblockType Docblock-defined type int<0, 10> for $num is always >= 0',
            ],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('redundantOperandsOfAnAndProvider')]
    public function testRedundantOperandsOfAnAndAreReportedOnce(string $code, array $expected): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => '[' . $issue->selected_text . '] ' . $issue->type . ' '
                . $issue->message,
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => str_starts_with($issue->type, 'Redundant'),
            ),
        );
        sort($issues);

        self::assertSame($expected, $issues);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function typeCheckAfterANarrowingProvider(): iterable
    {
        yield 'truthy string' => ['string', '$v && is_string($v)'];
        yield 'truthy array' => ['array<string>', '$v && is_array($v)'];
        yield 'truthy bool' => ['bool', '$v && is_bool($v)'];
        yield 'truthy scalar' => ['scalar', '$v && is_scalar($v)'];
        yield 'truthy positive range' => ['int<0, 10>', '$v && is_int($v)'];
        yield 'truthy negative range' => ['int<-10, 0>', '$v && is_int($v)'];
        yield 'not empty' => ['string', '!empty($v) && is_string($v)'];
        yield 'truthy string, object' => ['string', '$v && !$v instanceof DateTime'];
        yield 'truthy array, countable' => ['array<string>', '$v && is_countable($v)'];
        yield 'truthy string, other type' => ['string', '$v && $v !== 5'];
        yield 'truthy range, bound' => ['int<0, 10>', '$v && $v > 0'];
        yield 'not an empty string, truthy' => ['string', '$v !== "" && $v && is_string($v)'];
        yield 'truthy, other type excluded' => ['array<string>|string', '$v && !is_string($v) && is_array($v)'];
        yield 'string offset' => ['array<string>', 'isset($v["x"]) && is_array($v)'];
        yield 'unknown offset' => ['array<string>', 'isset($v[$k]) && is_array($v)'];
        yield 'offset of a string' => ['string', 'isset($v[$k]) && is_string($v)'];
        yield 'falsy' => ['string|bool', '!$v && $v !== false && is_string($v)'];
        yield 'not an empty string' => ['string|null', '$v !== "" && $v !== null && is_string($v)'];
        yield 'not the first of a range' => ['int<-5, 10>|null', '$v !== -5 && $v !== null && is_int($v)'];
        yield 'not the last of a range' => ['int<0, 10>|null', '$v !== 10 && $v !== null && is_int($v)'];
        yield 'not true' => ['bool|null', '$v !== true && $v !== null && is_bool($v)'];
        yield 'not loosely equal to 1' => ['bool|null', '$v != 1 && $v !== null && is_bool($v)'];
        yield 'bound of an int' => ['int|null', '$v < 5 && $v !== null && is_int($v)'];
        yield 'bound of a range' => ['int<-10, 10>|null', '$v < 5 && $v !== null && is_int($v)'];
        yield 'only value within a bound' => ['int<5, 10>|null', '$v <= 5 && $v !== null && is_int($v)'];
        yield 'minimum count' => ['array<string>|false', 'count($v) > 1 && $v !== false && is_array($v)'];
        yield 'exact count' => ['array<string>|false', 'count($v) === 2 && $v !== false && is_array($v)'];
    }

    #[DataProvider('typeCheckAfterANarrowingProvider')]
    public function testTypeCheckAfterANarrowingOfADocblockType(string $type, string $condition): void
    {
        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getTypeCheckIssues(
            '/** @param ' . $type . ' $v */
            function f($v, int $k): void { if (' . $condition . ') {} }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function typeCheckAfterANarrowingOfANativeTypeProvider(): iterable
    {
        yield 'truthy string' => ['string', '$v && is_string($v)'];
        yield 'truthy array' => ['array', '$v && is_array($v)'];
        yield 'truthy bool' => ['bool', '$v && is_bool($v)'];
        yield 'falsy' => ['string|bool', '!$v && $v !== false && is_string($v)'];
        yield 'bound of an int' => ['int', '$v < 5 && $v && is_int($v)'];
        yield 'offset of a string' => ['string', 'isset($v[$k]) && is_string($v)'];
    }

    #[DataProvider('typeCheckAfterANarrowingOfANativeTypeProvider')]
    public function testTypeCheckAfterANarrowingOfANativeType(string $type, string $condition): void
    {
        self::assertSame(['RedundantCondition'], $this->getTypeCheckIssues(
            'function f(' . $type . ' $v, int $k): void { if (' . $condition . ') {} }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function valueRuledOutByADocblockProvider(): iterable
    {
        yield 'other type' => ['string', 'if (!is_string($v)) { takes($v); }'];
        yield 'class-string' => ['class-string<Foo>', 'if (!is_a($v, Foo::class, true)) { takes($v); }'];
        yield 'object' => ['Foo', 'if (!$v instanceof Foo) { takes($v); }'];
        yield 'template' => ['T', 'if (!$v instanceof Foo) { takes($v); }'];
        yield 'null' => ['string', 'if ($v === null) { takes($v); }'];
        yield 'not set' => ['string', 'if (!isset($v)) { takes($v); }'];
        yield 'offset' => ['array{a: string}', 'if (!is_string($v["a"])) { takes($v["a"]); }'];
        yield 'bound' => ['positive-int', 'if ($v < 1) { takes($v); }'];
        yield 'list of values' => ['"a"|"b"', 'if (!in_array($v, ["a", "b"], true)) { takes($v); }'];
        yield 'last literal' => ['"a"|"b"', 'if ($v === "a") {} elseif ($v === "b") {} else { takes($v); }'];
        yield 'truthy first' => ['string', 'if ($v && !is_string($v)) { takes($v); }'];
        yield 'several checks' => ['string', 'if (!is_string($v) && !is_int($v) && $v !== null) { takes($v); }'];
        yield 'one of two checks' => ['Foo', 'if (is_int($v) || is_string($v)) { takes($v); }'];
        yield 'assignment' => ['string', 'if (!is_string($v)) { $w = $v; }'];
        yield 'return' => ['string', 'if (!is_string($v)) { return $v; }'];
        yield 'interpolation' => ['string', 'if (!is_string($v)) { throw new Exception("Bad value $v"); }'];
        yield 'cast to string' => ['string', 'if (!is_string($v)) { takes((string) $v); }'];
        yield 'cast to int' => ['string', 'if (!is_string($v)) { takes((int) $v); }'];
        yield 'cast to bool' => ['string', 'if (!is_string($v)) { takes((bool) $v); }'];
        yield 'cast to array' => ['string', 'if (!is_string($v)) { takes((array) $v); }'];
        yield 'cast to object' => ['string', 'if (!is_string($v)) { takes((object) $v); }'];
        yield 'intval()' => ['string', 'if (!is_string($v)) { takes(intval($v)); }'];
        yield 'boolval()' => ['string', 'if (!is_string($v)) { takes(boolval($v)); }'];
        yield 'item' => ['string', 'if (!is_string($v)) { takes($v[0]); }'];
        yield 'property' => ['string', 'if (!is_string($v)) { takes($v->foo); }'];
        yield 'power' => ['int', 'if (!is_int($v)) { takes(pow($v, 2)); }'];
        yield 'spliced array' => ['array<int>', 'if (!is_array($v)) { array_splice($v, 0, 1); takes($v); }'];
        yield 'static property' => ['string', 'if (!is_string($v)) { takes($v::$foo); }'];
        yield 'method call' => ['string', 'if (!is_string($v)) { takes($v->foo()); }'];
        yield 'result of a closure' => ['string', 'if (!is_string($v)) { $f = fn() => $v; takes($f()); }'];
        yield 'assertion of a docblock' => ['int', 'assertString($v); takes($v);'];
    }

    #[DataProvider('valueRuledOutByADocblockProvider')]
    public function testNoValueOnlyADocblockRulesOut(string $type, string $statement): void
    {
        self::assertSame(['NoValueGivenDocblockType'], $this->getNoValueIssues(
            '/**
             * @template T of Foo
             * @param ' . $type . ' $v
             */
            function f($v): mixed { ' . $statement . ' return 1; }',
        ));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function operationOnAValueRuledOutProvider(): iterable
    {
        yield 'offset read' => ['return $a[$v];'];
        yield 'offset checked' => ['return isset($a[$v]);'];
        yield 'offset written' => ['$a[$v] = 1; return $a;'];
        yield 'key of an array literal' => ['return [$v => 1];'];
        yield 'destructuring' => ['[$w] = $v; return $w;'];
        yield 'destructuring of several items' => ['["x" => $w, "y" => $x] = $v; return [$w, $x];'];
        yield 'array unpacked in an array' => ['return [...$v];'];
        yield 'unpacked argument' => ['return max(...$v);'];
        yield 'property assignment' => ['$v->p = 1; return 1;'];
        yield 'bitwise not' => ['return ~$v;'];
        yield 'bitwise not as an argument' => ['return dechex(~$v);'];
        yield 'bitwise not in an assignment' => ['$w = ~$v; return 1;'];
        yield 'clone' => ['return clone $v;'];
        yield 'properties of a clone' => ['return clone(new stdClass(), $v);'];
        yield 'variable function' => ['return $v();'];
        yield 'call_user_func()' => ['return call_user_func($v);'];
        yield 'new' => ['return new $v();'];
        yield 'static call' => ['return $v::create();'];
    }

    #[DataProvider('operationOnAValueRuledOutProvider')]
    public function testOperationOnAValueOnlyADocblockRulesOut(string $statement): void
    {
        $this->project_analyzer->getConfig()->level = 2;
        $this->project_analyzer->setPhpVersion('8.5', 'tests');

        self::assertSame(['DocblockTypeContradiction', 'NoValueGivenDocblockType'], $this->getIssues(
            '/**
             * @param float $v
             * @return mixed
             */
            function f($v, array $a) { if (!is_float($v)) { ' . $statement . ' } return $a; }',
        ));
    }

    #[DataProvider('operationOnAValueRuledOutProvider')]
    public function testOperationOnAValuePhpRulesOut(string $statement): void
    {
        $this->project_analyzer->getConfig()->level = 2;
        $this->project_analyzer->setPhpVersion('8.5', 'tests');

        self::assertSame(['TypeDoesNotContainType', 'NoValue'], $this->getIssues(
            '/** @return mixed */
            function f(float $v, array $a) { if (!is_float($v)) { ' . $statement . ' } return $a; }',
        ));
    }

    public function testNoValueOfAnArrayOnlyADocblockSaysIsAList(): void
    {
        self::assertSame(['NoValueGivenDocblockType'], $this->getNoValueIssues(
            '/** @param list<int> $v */
            function f(array $v): void { if (!array_is_list($v)) { takes($v); } }',
        ));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function valueRuledOutByPhpProvider(): iterable
    {
        yield 'native type' => ['function f(Foo $v): void { if (!$v instanceof Foo) { takes($v); } }'];
        yield 'native type ruled out by the assertion of a docblock' => [
            'function f(int $v): void { assertString($v); takes($v); }',
        ];
        yield 'division of a docblock type by zero' => [
            '/** @param int $v */
            function f($v): void { takes($v / 0); }',
        ];
        yield 'interpolated native type' => [
            'function f(string $v): void { if (!is_string($v)) { echo "Bad value $v"; } }',
        ];
        yield 'native type interpolated with a docblock one' => [
            '/** @param string $w */
            function f(string $v, $w): void { if (!is_string($v) && !is_string($w)) { echo "$w $v $w"; } }',
        ];
        yield 'condition checked again' => [
            '/** @param string $v */
            function f($v): void { if ($v) { if (!$v) { takes($v); } } }',
        ];
        yield 'function that never returns' => [
            '/** @return never */
            function fail() { exit(); }
            $v = fail();',
        ];
    }

    #[DataProvider('valueRuledOutByPhpProvider')]
    public function testNoValuePhpRulesOut(string $code): void
    {
        self::assertSame(['NoValue'], $this->getNoValueIssues($code));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function useOfAValueRuledOutByADocblockProvider(): iterable
    {
        yield 'argument' => ['takes($v);'];
        yield 'assignment' => ['$w = $v;'];
        yield 'call without a value' => ['takes(intval($v));'];
    }

    /**
     * PHP doesn't check the docblock: the code that follows can run
     */
    #[DataProvider('useOfAValueRuledOutByADocblockProvider')]
    public function testCodeAfterAValueOnlyADocblockRulesOutIsAnalysed(string $statement): void
    {
        $this->project_analyzer->getConfig()->level = 3;

        self::assertContains('InvalidScalarArgument', $this->getIssues(
            'function takes(string|int $v): void { echo $v; }
            /** @param string $v */
            function f($v): void { if (!is_string($v)) { ' . $statement . ' strlen(5); } }',
        ));
    }

    public function testCodeAfterACallOfAMemoizedMethodOnlyADocblockRulesOutIsAnalysed(): void
    {
        self::assertContains('InvalidScalarArgument', $this->getIssues(
            'final class A {
                /** @var mixed */
                private $v;
                /**
                 * @return string
                 * @psalm-mutation-free
                 */
                function v() { return $this->v; }
                function f(): void { if (!is_string($this->v())) { var_dump($this->v()); strlen(5); } }
            }',
        ));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function statementWithoutValueProvider(): iterable
    {
        yield 'function call' => ['if (!is_string($v)) { $x = 5; intval($v); }'];
        yield 'method call' => ['if (!is_string($v)) { $x = 5; $v->foo(); }'];
        yield 'assignment' => ['if (!is_string($v)) { $x = 5; $v = (int) $v; }'];
        yield 'ternary' => ['is_string($v) ? 1 : $v->foo($x = 5);'];
        yield 'match' => ['match (true) { is_string($v) => 1, default => $v->foo($x = 5) };'];
    }

    #[DataProvider('statementWithoutValueProvider')]
    public function testWhatABranchOnlyADocblockRulesOutAssignsIsKept(string $statement): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        self::assertContains('InvalidScalarArgument', $this->getIssues(
            '/** @param string $v */
            function f($v): void {
                $x = "a";
                ' . $statement . '
                strlen($x);
            }',
        ));
    }

    /**
     * @return iterable<string, array{1|3}>
     * @psalm-pure
     */
    public static function levelProvider(): iterable
    {
        yield 'reported' => [1];
        yield 'hidden' => [3];
    }

    /**
     * @param 1|3 $level
     */
    #[DataProvider('levelProvider')]
    public function testConversionOfAValueOnlyADocblockRulesOutKeepsTheType(int $level): void
    {
        $this->project_analyzer->getConfig()->level = $level;

        self::assertSame(['InvalidScalarArgument'], array_values(array_filter(
            $this->getIssues(
                '/** @param int $v */
                function f($v): void {
                    if (!is_int($v)) { $v = (int) $v; }
                    strlen($v);
                }',
            ),
            static fn(string $type): bool => $type === 'InvalidScalarArgument' || str_starts_with($type, 'Mixed'),
        )));
    }

    public function testSuppressingNoValueSuppressesTheDocblockOne(): void
    {
        self::assertSame([], $this->getNoValueIssues(
            '/**
             * @param string $v
             * @psalm-suppress NoValue
             */
            function f($v): void { if (!is_string($v)) { takes($v); } }',
        ));
    }

    public function testCountOfANonEmptyListADocblockGives(): void
    {
        self::assertSame(['RedundantCondition'], $this->getTypeCheckIssues(
            '/** @param list<int> $v */
            function f(array $v): void { if ($v !== []) { if (count($v) > 0) {} } }',
        ));
    }

    public function testTypeCheckOfAValueADocblockAlreadyRuledOut(): void
    {
        self::assertSame(
            ['DocblockTypeContradiction', 'RedundantConditionGivenDocblockType'],
            $this->getTypeCheckIssues(
                '/** @param string $v */
                function f($v): void { if (!is_string($v) && !is_int($v) && $v !== null) {} }',
            ),
        );
    }

    public function testValueRuledOutByADocblockLeavesTheOtherValuesNative(): void
    {
        self::assertSame(['DocblockTypeContradiction', 'RedundantCondition'], $this->getTypeCheckIssues(
            '/** @param string $v */
            function f($v): void {
                if (!is_string($v)) {} else { $v = 5; }
                if (is_int($v)) {}
            }',
        ));
    }

    public function testCastCallAndImpossibleCheckAfterANarrowingOfADocblockType(): void
    {
        self::assertSame(
            [
                'RedundantCastGivenDocblockType',
                'RedundantFunctionCallGivenDocblockType',
                'DocblockTypeContradiction',
            ],
            $this->getTypeCheckIssues(
                '/** @param lowercase-string $v */
                function f($v): void {
                    if ($v) { echo (string) $v; echo strtolower($v); }
                    if ($v && $v instanceof DateTime) {}
                }',
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function valueCheckAfterANarrowingProvider(): iterable
    {
        yield 'truthy again' => ['string', 'if ($v) { if ($v) {} }'];
        yield 'not an empty string' => ['string', 'if ($v && $v !== "") {}'];
        yield 'not null' => ['string', 'if ($v && $v !== null) {}'];
        yield 'not false' => ['bool', 'if ($v && $v !== false) {}'];
        yield 'not true again' => ['bool|null', 'if ($v !== true && $v !== null && $v !== true) {}'];
        yield 'not false again' => ['bool|null', 'if ($v !== false && $v !== null && $v !== false) {}'];
        yield 'truthy after an offset' => ['array<string>', 'if (isset($v[$k]) && $v) {}'];
    }

    /**
     * The first condition is what guarantees the second one, whatever the value is
     */
    #[DataProvider('valueCheckAfterANarrowingProvider')]
    public function testValueCheckAfterANarrowingOfADocblockType(string $type, string $statement): void
    {
        self::assertSame(['RedundantCondition'], $this->getTypeCheckIssues(
            '/** @param ' . $type . ' $v */
            function f($v, int $k): void { ' . $statement . ' }',
        ));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function conditionCheckedAgainProvider(): iterable
    {
        yield 'truthy' => ['string', '$v', '$v'];
        yield 'truthy bool' => ['bool', '$v', '$v'];
        yield 'bound of an int' => ['int|null', '$v < 5 && $v !== null', '$v < 10'];
        yield 'count' => ['array<string>|false', 'count($v) > 1 && $v !== false', 'count($v) > 0'];
        yield 'falsy' => ['string|false', '!$v && $v !== false', '!$v'];
    }

    #[DataProvider('conditionCheckedAgainProvider')]
    public function testVariableDefinedWhereTheConditionOnADocblockTypeIsCheckedAgain(
        string $type,
        string $condition,
        string $redundant_condition,
    ): void {
        $issues = $this->getTypeCheckIssues(
            '/** @param ' . $type . ' $v */
            function f($v): int {
                if (' . $condition . ') {
                    if (' . $redundant_condition . ') { $a = 1; }
                    return $a;
                }
                return 0;
            }',
        );

        self::assertCount(1, $issues);
        self::assertStringStartsWith('RedundantCondition', $issues[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callProvingTheTypeProvider(): iterable
    {
        yield 'argument' => ['Foo|null', 'if ($v) { takesFoo($v); if ($v instanceof Foo) {} }'];
        yield 'argument of a narrowed type' => ['string', 'if ($v) { takesString($v); if (is_string($v)) {} }'];
        yield 'argument of the same type' => ['string', 'if ($v) { takesTruthy($v); if (is_string($v)) {} }'];
        yield 'argument after a return' => ['Foo|null', 'if (!$v) { return; } takesFoo($v); if ($v instanceof Foo) {}'];
        yield 'method call' => ['Foo|null', 'if ($v) { $v->m(); if ($v instanceof Foo) {} }'];
    }

    #[DataProvider('callProvingTheTypeProvider')]
    public function testTypeCheckAfterACallProvedANarrowedDocblockType(string $type, string $statement): void
    {
        self::assertSame(['RedundantCondition'], $this->getTypeCheckIssues(
            'class Foo { public function m(): void {} }
            function takesFoo(Foo $f): void {}
            function takesString(string $s): void {}
            /** @param non-falsy-string $s */
            function takesTruthy(string $s): void {}
            /** @param ' . $type . ' $v */
            function f($v): void { ' . $statement . ' }',
        ));
    }

    public function testImpossibleTrueAfterANarrowingOfADocblockTypeIsReportedAsOneType(): void
    {
        self::assertSame(['DocblockTypeContradiction'], $this->getTypeCheckIssues(
            '/** @param array<string> $v */
            function f($v): void {
                if ($v) {
                    if (true === $v) {}
                    if ($v === true) {}
                }
            }',
        ));
    }

    public function testImpossibleValueAfterANarrowingOfADocblockType(): void
    {
        self::assertSame(['TypeDoesNotContainType'], $this->getTypeCheckIssues(
            '/**
             * @param string $v
             * @param bool $w
             */
            function f($v, $w): void {
                if ($v && $v === "") {}
                if ($w && $w === false) {}
            }',
        ));
    }

    public function testTypeCheckAfterACaseOfADocblockEnumIsExcluded(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getTypeCheckIssues(
            'enum E { case A; case B; case C; }
            /** @param E|null $v */
            function f($v): void { if ($v !== E::A && $v !== null && $v instanceof E) {} }',
        ));
    }

    public function testTypeCheckAfterABranchReplacedANarrowedDocblockType(): void
    {
        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getTypeCheckIssues(
            '/** @param string $v */
            function f($v): void {
                if (!$v) { return; }
                if (rand(0, 1)) { $v = "abc"; }
                if (is_string($v)) {}
            }',
        ));
    }

    public function testTypeCheckDoesNotProveTheBoolLiteralOfADocblockUnion(): void
    {
        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getTypeCheckIssues(
            '/** @param true|string $v */
            function f($v): void { if (is_bool($v) && $v === true) {} }',
        ));
    }

    public function testCheckOfAnOffsetKeepsWhatWasKnownOfADocblockArray(): void
    {
        // `$v` is an object where the limit is truthy
        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getIssues(
            '/** @param array|object $term */
            function f($term, string $c, string $field): void {
                $is_object = is_object($term);
                if (!$is_object) {
                    if (isset($term[$field])) { echo 1; }
                }
                if ($is_object) { $term->filter = $c; } else { $term["filter"] = $c; }
            }
            class N { public function label(): string { return ""; } }
            /** @return N|null */
            function load() { return rand(0, 1) ? new N : null; }
            class A {
                /** @var array */
                public $options = [];
                public function f(): string {
                    $v = load();
                    if (empty($v) && $this->options["limit"]) { return ""; }
                    if (rand(0, 1)) { if ($this->options["limit"] && $v) { echo 1; } }
                    return $this->options["limit"] ? $v->label() : "";
                }
            }',
        ));
    }

    public function testTypeCheckAfterATypeCheckOfADocblockType(): void
    {
        // the first is_string() is what guarantees the last one
        self::assertSame(['RedundantCondition'], $this->getTypeCheckIssues(
            '/** @param mixed $v */
            function f($v): void { if (is_string($v) && $v && is_string($v)) {} }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function resultOfDocblockOperandsProvider(): iterable
    {
        yield 'or' => ['int', '(int) ($v | $w)'];
        yield 'xor' => ['int', '(int) ($v ^ $w)'];
        yield 'and' => ['int', '(int) ($v & $w)'];
        yield 'or of literals' => ['1|2', '(int) ($v | $w)'];
        yield 'or of strings' => ['string', '(string) ($v | $w)'];
        yield 'xor of strings' => ['string', '(string) ($v ^ $w)'];
        yield 'xor with a native string' => ['string', '(string) ($v ^ "a")'];
        yield 'or of narrowed ints' => ['int', '$v && $w && (int) ($v | $w)'];
        yield 'addition of ints' => ['int<0, 10>', '(int) ($v + 1)'];
        yield 'subtraction of ints' => ['int<0, 10>', '(int) (1 - $v)'];
        yield 'multiplication of ints' => ['int<0, 10>', '(int) ($v * 2)'];
        yield 'addition of floats' => ['float', '(float) ($v + $w)'];
        yield 'division of floats' => ['float', '(float) ($v / $w)'];
        yield 'division of a float' => ['float', '(float) ($v / 2)'];
        yield 'power of ints' => ['int<0, 3>', '(int) ($v ** 2)'];
        yield 'pow()' => ['int<0, 3>', '(int) pow($v, 2)'];
        yield 'bitwise not' => ['int', '(int) ~$v'];
        yield 'negation' => ['int<0, 10>', '(int) -$v'];
        yield 'max()' => ['int', '(int) max(1, $v)'];
        yield 'min()' => ['int', '(int) min(1, $v)'];
        yield 'max() of docblock types' => ['int', '(int) max($v, $w)'];
        yield 'max() of a narrowed int' => ['int', '$v > 5 ? (int) max(1, $v) : 0'];
        yield 'max() of unpacked items' => ['list<int>', '(int) max(1, 2, ...$v)'];
        yield 'max() of strings' => ['string', '(string) max("a", $v)'];
    }

    /**
     * PHP gives another kind of result for other operands: a string for two strings, a float for a float
     */
    #[DataProvider('resultOfDocblockOperandsProvider')]
    public function testCastOfTheResultOfDocblockOperands(string $type, string $expression): void
    {
        self::assertSame(['RedundantCastGivenDocblockType'], $this->getTypeCheckIssues(
            '/**
             * @param ' . $type . ' $v
             * @param ' . $type . ' $w
             */
            function f($v, $w): void { echo ' . $expression . '; }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function resultPhpGuaranteesProvider(): iterable
    {
        yield 'or with a native int' => ['int', '(int) ($v | $i)'];
        yield 'and with a literal' => ['int', '(int) ($v & 0xff)'];
        yield 'or with a native bool' => ['int', '(int) ($v | ($i > 1))'];
        yield 'modulo' => ['int', '(int) ($v % $w)'];
        yield 'left shift' => ['int', '(int) ($v << $w)'];
        yield 'right shift' => ['int', '(int) ($v >> $w)'];
        yield 'multiplication by a native float' => ['float', '(float) ($v * 2.0)'];
        yield 'pow() of a native float' => ['float', '(float) pow($v, 2.5)'];
        yield 'concatenation' => ['string', '(string) ($v . $w)'];
        yield 'or of native ints' => ['int', '(int) ($i | $i)'];
        yield 'addition of native ints' => ['int', '(int) ($i % 5 + 1)'];
        yield 'bitwise not of a native int' => ['int', '(int) ~$i'];
        yield 'negation of a native int' => ['int', '(int) -($i % 5)'];
        yield 'max() of native ints' => ['int', '(int) max(1, $i)'];
        yield 'count()' => ['non-empty-array<int>', '(int) count($v)'];
    }

    #[DataProvider('resultPhpGuaranteesProvider')]
    public function testCastOfAResultPhpGuaranteesWhateverTheDocblockOperandsAre(string $type, string $expression): void
    {
        self::assertSame(['RedundantCast'], $this->getTypeCheckIssues(
            '/**
             * @param ' . $type . ' $v
             * @param ' . $type . ' $w
             */
            function f($v, $w, int $i): void { echo ' . $expression . '; }',
        ));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function resultOfCastDocblockOperandsProvider(): iterable
    {
        yield 'xor' => ['(int) ((int) $v ^ (int) $w)'];
        yield 'or with one cast' => ['(int) ($v | (int) $w)'];
        yield 'bitwise not' => ['(int) ~(int) $v'];
        yield 'negation' => ['(int) -(int) $v'];
        yield 'min()' => ['(int) min((int) $v, (int) $w)'];
    }

    #[DataProvider('resultOfCastDocblockOperandsProvider')]
    public function testCastOfTheResultOfCastDocblockOperands(string $expression): void
    {
        // only the inner casts are redundant because of the docblock
        self::assertSame(['RedundantCastGivenDocblockType', 'RedundantCast'], $this->getTypeCheckIssues(
            '/**
             * @param int<0, 10> $v
             * @param int<0, 10> $w
             */
            function f($v, $w): void { echo ' . $expression . '; }',
        ));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function checkOfAResultProvider(): iterable
    {
        yield 'type of an or' => ['$v | $w', 'is_int($r)', 'RedundantConditionGivenDocblockType'];
        yield 'other type of an or' => ['$v | $w', 'is_string($r)', 'DocblockTypeContradiction'];
        yield 'negated type of an or' => ['$v | $w', '!is_int($r)', 'DocblockTypeContradiction'];
        yield 'bound of an addition' => ['$v + 1', '$r > 20', 'DocblockTypeContradiction'];
        yield 'type of max()' => ['max(1, $v)', 'is_int($r)', 'RedundantConditionGivenDocblockType'];
        yield 'other type of max()' => ['max(1, $v)', 'is_string($r)', 'DocblockTypeContradiction'];
        yield 'bound of max()' => ['max(1, $v)', '$r > 20', 'DocblockTypeContradiction'];
        yield 'type of a modulo' => ['$v % 5', 'is_int($r)', 'RedundantCondition'];
        yield 'type of an or with a literal' => ['$v | 1', 'is_int($r)', 'RedundantCondition'];
        yield 'an or is never null' => ['$v | $w', '$r === null', 'TypeDoesNotContainNull'];
    }

    #[DataProvider('checkOfAResultProvider')]
    public function testCheckOfTheResultOfDocblockOperands(string $expression, string $condition, string $issue): void
    {
        self::assertSame([$issue], $this->getTypeCheckIssues(
            '/**
             * @param int<0, 10> $v
             * @param int<0, 10> $w
             */
            function f($v, $w): void {
                $r = ' . $expression . ';
                if (' . $condition . ') {}
            }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function checkOfAnUnnamedResultProvider(): iterable
    {
        yield 'type of an or' => ['is_int($v | $w)', 'RedundantConditionGivenDocblockType'];
        yield 'negated type of an or' => ['!is_int($v | $w)', 'DocblockTypeContradiction'];
        yield 'other type of a multiplication' => ['is_string($v * 2)', 'DocblockTypeContradiction'];
        yield 'negated other type of a multiplication' => [
            '!is_string($v * 2)',
            'RedundantConditionGivenDocblockType',
        ];
        yield 'other type of a bitwise not' => ['is_string(~$v)', 'DocblockTypeContradiction'];
        yield 'gettype()' => ['gettype($v * 2) === "string"', 'DocblockTypeContradiction'];
        yield 'negated gettype()' => ['gettype($v * 2) !== "string"', 'RedundantConditionGivenDocblockType'];
        yield 'get_debug_type()' => ['get_debug_type($v | $w) === "int"', 'RedundantConditionGivenDocblockType'];
        yield 'type of a narrowed string' => ['is_string($s ? $s : "a")', 'RedundantConditionGivenDocblockType'];
        yield 'class of a narrowed string' => ['($s ? $s : "a") instanceof A', 'DocblockTypeContradiction'];
        yield 'negated class of a narrowed string' => [
            '!($s ? $s : "a") instanceof A',
            'RedundantConditionGivenDocblockType',
        ];
        yield 'an or is never null' => ['is_null($v | $w)', 'TypeDoesNotContainType'];
        yield 'negated null check of an or' => ['!is_null($v | $w)', 'RedundantCondition'];
        yield 'type of a modulo' => ['is_int($v % 5)', 'RedundantCondition'];
        yield 'other type of an or with a literal' => ['is_string($v | 1)', 'TypeDoesNotContainType'];
        yield 'type of native ints' => ['is_int($i | $i)', 'RedundantCondition'];
    }

    #[DataProvider('checkOfAnUnnamedResultProvider')]
    public function testTypeCheckOfAnUnnamedResultOfDocblockOperands(string $condition, string $issue): void
    {
        self::assertSame([$issue], $this->getTypeCheckIssues(
            'final class A {}
            /**
             * @param int<0, 10> $v
             * @param int<0, 10> $w
             * @param string $s
             */
            function f($v, $w, $s, int $i): void { if (' . $condition . ') {} }',
        ));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     * @psalm-pure
     */
    public static function assignmentOfADocblockOperandProvider(): iterable
    {
        yield 'or' => ['int', '$v |= $w'];
        yield 'addition' => ['int<0, 10>', '$v += 2'];
        yield 'increment' => ['int<0, 10>', '$v++'];
        yield 'decrement' => ['int<0, 10>', '--$v'];
        yield 'increment of a string' => ['"a"|"b"', '$v++', 'string'];
    }

    #[DataProvider('assignmentOfADocblockOperandProvider')]
    public function testCastAfterAnAssignmentWithADocblockOperand(
        string $type,
        string $statement,
        string $cast = 'int',
    ): void {
        self::assertSame(['RedundantCastGivenDocblockType'], $this->getTypeCheckIssues(
            '/**
             * @param ' . $type . ' $v
             * @param ' . $type . ' $w
             */
            function f($v, $w): void { ' . $statement . '; echo (' . $cast . ') $v; }',
        ));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function conditionOnAResultProvider(): iterable
    {
        yield 'or' => ['$v | $w', 'is_int($r)'];
        yield 'addition' => ['$v + 1', '$r > 0'];
        yield 'max()' => ['max(1, $v)', '$r > 0'];
        yield 'loop' => ['0; foreach ([1, 2] as $_) { $r = $v | $w; }', 'is_int($r)'];
    }

    #[DataProvider('conditionOnAResultProvider')]
    public function testVariableDefinedWhereAConditionOnTheResultOfDocblockOperandsAlwaysHolds(
        string $expression,
        string $condition,
    ): void {
        self::assertSame(['RedundantConditionGivenDocblockType'], $this->getIssues(
            '/**
             * @param int<0, 10> $v
             * @param int<0, 10> $w
             */
            function f($v, $w): int {
                $r = ' . $expression . ';
                if (' . $condition . ') { $a = 1; }
                return $a;
            }',
        ));
    }

    /**
     * @return list<string>
     */
    private function getTypeCheckIssues(string $code): array
    {
        return array_values(array_filter(
            $this->getIssues($code),
            static fn(string $type): bool => str_starts_with($type, 'Redundant')
                || str_starts_with($type, 'TypeDoesNotContain')
                || str_starts_with($type, 'Docblock')
                || str_starts_with($type, 'PossiblyUndefined'),
        ));
    }

    /**
     * @return list<string>
     */
    private function getNoValueIssues(string $code): array
    {
        return array_values(array_filter(
            $this->getIssues(
                'final class Foo {}
                function takes(object|string|int|float|bool|array|null $v): void { echo get_debug_type($v); }
                /** @psalm-assert string $v */
                function assertString(mixed $v): void { echo get_debug_type($v); }
                ' . $code,
            ),
            static fn(string $type): bool => str_starts_with($type, 'NoValue'),
        ));
    }

    /**
     * The types of the issues Psalm reports in the code, each one once
     *
     * @return list<string>
     */
    private function getIssues(string $code): array
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            ' . $code);

        $this->analyzeFile($file_path, new Context());

        return array_values(array_unique(array_map(
            static fn(IssueData $issue): string => $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        )));
    }

    public function testAssertOfATypeCheckFunctionIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(string $s, int $i, array $a, ?int $n): void {
                    assert(is_string($s));
                    assert(is_int($i));
                    assert(is_array($a));
                    assert(is_int($n));
                    if (is_string($s)) {}
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                ['RedundantCondition', 3, 21],
                ['RedundantCondition', 4, 21],
                ['RedundantCondition', 5, 21],
                ['RedundantConditionGivenDocblockType', 7, 25],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->column_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testTypeCheckOfARememberedCallIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(float $f): void {
                    if (is_float(round($f))) {}
                    if (is_string(round(3.5))) {}
                    if (is_int(intdiv(8, 2))) {}
                    if (gettype(round($f)) === "double") {}
                    if (get_debug_type(round($f)) !== "float") {}
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                ['RedundantCondition', 3, 25],
                ['TypeDoesNotContainType', 4, 25],
                ['RedundantCondition', 5, 25],
                ['RedundantCondition', 6, 25],
                ['TypeDoesNotContainType', 7, 25],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->column_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testTypeCheckInTheArgumentOfACallInAssertIsStillReported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class K {
                    public function m(bool $b): bool {
                        return $b;
                    }
                }

                function foo(bool $b): bool {
                    return $b;
                }

                function f(int $i, K $k): void {
                    assert(foo(is_int($i)));
                    assert($k->m(is_int($i)));
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                ['RedundantCondition', 13, 32],
                ['RedundantCondition', 14, 34],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->column_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testPropertyThatAMethodCalledInTheConditionWritesWithoutRememberingPropertyAssignments(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Counter {
                    public int $n = 1;

                    public function reset(): bool {
                        $this->n = 0;
                        return true;
                    }
                }

                function f(Counter $c): void {
                    if ($c->n && $c->reset() && $c->n) {
                        echo "if";
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPropertyThatACallWritesWithoutRememberingPropertyAssignments(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Counter {
                    public int $n = 1;
                }

                function write(object $o, string $name): bool {
                    $o->{$name} = 0;
                    return true;
                }

                function f(Counter $c): void {
                    if ($c->n && write($c, "n") && $c->n) {
                        echo "if";
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMixedAssignmentOfALoopWhoseConditionsCallAMethodWritingAProperty(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Dumper {
                    private bool $used = false;

                    private function dumpValue(mixed $v, bool $interpolate = true): string {
                        $this->used = true;
                        return "";
                    }

                    public function isTrivial(array $args): bool {
                        foreach ($args as $arg) {
                            if (!$arg) {
                                continue;
                            }
                            if (is_array($arg) && 3 >= count($arg)) {
                                foreach ($arg as $k => $v) {
                                    if ($this->dumpValue($k) !== $this->dumpValue($k, false)) {
                                        return false;
                                    }
                                    if (!$v) {
                                        continue;
                                    }
                                    if (!is_scalar($v) || $this->dumpValue($v) !== $this->dumpValue($v, false)) {
                                        return false;
                                    }
                                }
                            } elseif (!is_scalar($arg) || $this->dumpValue($arg) !== $this->dumpValue($arg, false)) {
                                return false;
                            }
                        }

                        return true;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): array => [$issue->line_from, $issue->message],
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment',
            )),
        );
        sort($issues);

        self::assertSame(
            [
                [11, 'Unable to determine the type that $arg is being assigned to'],
                [16, 'Unable to determine the type that $v is being assigned to'],
            ],
            $issues,
        );
    }

    public function testMessagesOfACoalesceOnACallNameTheCodeOfTheOperand(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    /** @return object */
                    public function m() { return new stdClass; }
                }

                function f(A $a): object {
                    return $a->m() ?? new stdClass;
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                'RedundantConditionGivenDocblockType: Docblock-defined type object for $a->m() is never null',
                'DocblockTypeContradiction: Cannot resolve types for $a->m() - docblock-defined type object does not '
                    . 'contain null',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMessagesOfAnIdentityWithALiteralNameTheLiteralAsAType(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                enum E { case A; }

                function f(string $s): void {
                    $empty = '';
                    if ($empty === '') {}
                    if ($s !== '') {
                        return;
                    }
                    if ($s === 'abc') {}
                    $five = 5;
                    if ($five === 5) {}
                    $half = 1.5;
                    if ($half === 1.5) {}
                    $case = E::A;
                    if ($case === E::A) {}
                    $ten = 10;
                    if ($ten !== 10) {}
                }

                /** @param 5 $d */
                function g(int $d): void {
                    if ($d === 5) {}
                    if ($d === 6) {}
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                "RedundantCondition: Type '' for \$empty is always ''",
                "TypeDoesNotContainType: 'abc' cannot be identical to ''",
                "TypeDoesNotContainType: Type '' for \$s is never 'abc'",
                'RedundantCondition: Type 5 for $five is always 5',
                'RedundantCondition: Type float(1.5) for $half is always float(1.5)',
                'RedundantCondition: Type enum(E::A) for $case is always enum(E::A)',
                'TypeDoesNotContainType: Type 10 for $ten is always 10, so its negation can never be true',
                'RedundantConditionGivenDocblockType: Docblock-defined type 5 for $d is always 5',
                'DocblockTypeContradiction: 6 does not contain 5',
                'DocblockTypeContradiction: Docblock-defined type 5 for $d is never 6',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * A check that holds of the bound of a template is redundant, like the check of a variable of that type
     */
    #[DataProvider('providerCheckOfATemplate')]
    public function testCheckOfATemplateIsRedundantWhenItHoldsOfTheBound(
        string $redundant_bound,
        string $other_bound,
        string $check,
    ): void {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class A { public function m(): void {} }
            /**
             * @template T of ' . $redundant_bound . '
             * @template U of T
             * @template V of ' . $other_bound . '
             * @param T $t
             * @param U $u
             * @param V $v
             * @param T|V $w
             */
            function f($t, $u, $v, $w): void {
                if (' . sprintf($check, '$t') . ') {}
                if (' . sprintf($check, '$u') . ') {}
                if (' . sprintf($check, '$v') . ') {}
                if (' . sprintf($check, '$w') . ') {}
            }');

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['RedundantConditionGivenDocblockType on line 13', 'RedundantConditionGivenDocblockType on line 14'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' on line ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerCheckOfATemplate(): iterable
    {
        yield 'is_string' => ['string', 'string|int', 'is_string(%s)'];
        yield 'is_int' => ['int', 'string|int', 'is_int(%s)'];
        yield 'is_float' => ['float', 'float|int', 'is_float(%s)'];
        yield 'is_bool' => ['bool', 'bool|int', 'is_bool(%s)'];
        yield 'true' => ['true', 'bool', '%s === true'];
        yield 'is_scalar' => ['scalar', 'scalar|null', 'is_scalar(%s)'];
        yield 'is_numeric' => ['int|float', 'int|string', 'is_numeric(%s)'];
        yield 'is_object' => ['object', 'object|int', 'is_object(%s)'];
        yield 'is_resource' => ['resource', 'resource|int', 'is_resource(%s)'];
        yield 'is_countable' => ['array', 'array|int', 'is_countable(%s)'];
        yield 'is_iterable' => ['iterable', 'iterable|int', 'is_iterable(%s)'];
        yield 'Traversable' => ['Traversable', 'Traversable|int', '%s instanceof Traversable'];
        yield 'is_array' => ['array', 'array|int', 'is_array(%s)'];
        yield 'array_is_list' => ['list<int>', 'array<int>', 'array_is_list(%s)'];
        yield 'is_callable' => ['callable', 'callable|int', 'is_callable(%s)'];
        yield 'method_exists' => ['A', 'A|Exception', 'method_exists(%s, "m")'];
    }

    /**
     * What holds of each shape is reported of their union only, and not once more of one of them
     */
    #[DataProvider('providerCheckOfDisjointShapes')]
    public function testRedundantCheckOfDisjointShapesIsReportedOnce(string $check): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            $x = rand(0, 1) ? ["a" => 1] : ["b" => "x"];
            if (' . $check . '($x)) {}');

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ["RedundantCondition: Type array{a?: 1, b?: 'x'} for \$x is always "],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': '
                    . substr($issue->message, 0, (int) strpos($issue->message, 'always ') + 7),
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerCheckOfDisjointShapes(): iterable
    {
        yield 'is_array' => ['is_array'];
        yield 'is_countable' => ['is_countable'];
        yield 'is_iterable' => ['is_iterable'];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'emptyOnAKeyAnUnsealedShapeDoesNotList' => [
                'code' => '<?php
                    /** @param stdClass[] $a */
                    function inElseIf(array $a): void {
                        if (empty($a["a"])) {
                            echo "no a";
                        } elseif (empty($a["b"])) {
                            echo "no b";
                        }
                    }

                    /** @param stdClass[] $a */
                    function either(array $a): void {
                        if (empty($a["a"]) || empty($a["b"])) {
                            echo "missing";
                        }
                    }

                    /** @param array{a: stdClass, ...<string, stdClass>} $a */
                    function unsealed(array $a): void {
                        if (empty($a["b"])) {
                            echo "no b";
                        }
                    }',
            ],
            'truthinessOfAScalarWithAFalsyOrTruthyDefaultIsNotRedundant' => [
                'code' => '<?php
                    function f(int|string|float|bool $s): string {
                        $t = $s ?: 0;
                        if ($t) {
                            return "truthy";
                        }
                        return "falsy";
                    }

                    /** @param scalar $s */
                    function g($s): string {
                        $t = $s ? "yes" : $s;
                        if ($t) {
                            return "truthy";
                        }
                        return "falsy";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'gettypeAndGetDebugTypeOfAnExpressionThatMayHoldAreNotReported' => [
                'code' => '<?php
                    function f(mixed $m, int|string $u): void {
                        echo gettype($m) === "string" ? 1 : 2;
                        echo gettype($u ?: 0) === "string" ? 1 : 2;
                        echo gettype(rand(0, 1) ? 1 : "a") === "string" ? 1 : 2;
                        echo get_debug_type(rand(0, 1) ? 1 : "a") === "string" ? 1 : 2;
                        echo get_debug_type(new RuntimeException()) === RuntimeException::class ? 1 : 2;
                        echo get_debug_type(new RuntimeException()) === Exception::class ? 1 : 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOffsetOfAShapeItemThatMayBeAnArrayAccessObject' => [
                'code' => '<?php
                    /** @param array{a: array{b: int}|ArrayAccess<string, int>} $t */
                    function f(array $t): void {
                        if (isset($t["a"]["b"])) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAnOffsetUnderLiteralKeysOneOfWhichMayBeUnset' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b?: int} $s
                     * @param "a"|"b" $k
                     */
                    function f(array $s, string $k): void {
                        if (isset($s[$k])) {
                            echo $s[$k];
                        }
                    }',
            ],
            'extensionLoadedAndFunctionOfTheExtension' => [
                'code' => '<?php
                    function f(): void {
                        if (\extension_loaded("pcntl") && \function_exists("pcntl_signal")) {
                            echo 1;
                        }
                    }',
            ],
            'twoFunctionsOfOneExtension' => [
                'code' => '<?php
                    function f(string $e): void {
                        if ("syslog" === $e && \function_exists("openlog") && \function_exists("syslog")) {
                            echo 1;
                        }
                    }',
            ],
            'twoClassesOfOneExtension' => [
                'code' => '<?php
                    function f(): void {
                        if (\class_exists("Redis") && \class_exists("RedisCluster")) {
                            echo 1;
                        }
                    }',
            ],
            'twoFunctionsOfOnePhpVersion' => [
                'code' => '<?php
                    function f(): void {
                        if (\function_exists("array_is_list") && \function_exists("enum_exists")) {
                            echo 1;
                        }
                    }',
            ],
            'functionOfAnExtensionAndAnotherOneMissing' => [
                'code' => '<?php
                    function f(): void {
                        if (\function_exists("openlog") && !\function_exists("syslog")) {
                            echo 1;
                        }
                    }',
            ],
            'functionsOfTwoPhpVersions' => [
                'code' => '<?php
                    function f(): void {
                        if (\function_exists("array_is_list") && \function_exists("str_contains")) {
                            echo 1;
                        }
                    }',
            ],
            'functionOfAPhpVersionAndOneOfAnOlderVersionMissing' => [
                'code' => '<?php
                    function f(): void {
                        if (\function_exists("array_is_list") && !\function_exists("str_contains")) {
                            echo 1;
                        }
                    }',
            ],
            'missingFunctionOfAnExtensionSaysNothingOfAnotherOne' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ((\function_exists("openlog") || $b) && (\function_exists("syslog") || $b)) {
                            echo 1;
                        }
                    }',
            ],
            'notIdenticalToAVariableOfSeveralLiteralsDoesNotExcludeThem' => [
                'code' => '<?php
                    /** @param 1|2|3|5 $old */
                    function changeType(int $new, int $old): bool {
                        if ($new === $old) {
                            return true;
                        }
                        if (!in_array($new, [2, 3, 5], true)) {
                            return false;
                        }
                        return true;
                    }

                    /** @param 1|2 $old */
                    function same(int $new, int $old): int {
                        if ($new !== $old) {
                            return 0;
                        }
                        /** @psalm-check-type-exact $new = 1|2 */
                        return $new;
                    }',
            ],
            'assertionOfStaticOnAnInterfaceReceiverIsNotImplied' => [
                'code' => '<?php
                    interface Comparable {
                        /** @psalm-assert-if-true static $object */
                        public function equals(Comparable $object): bool;
                    }

                    function f(Comparable $left, Comparable $right): void {
                        if ($left->equals($right)) {
                            echo "yes";
                        }
                    }',
            ],
            'notIdenticalToABoolLiteralOfATemplateBoundedByMixed' => [
                'code' => '<?php
                    /**
                     * @template U
                     * @param U $u
                     */
                    function notTrue($u): int {
                        if ($u !== true) {
                            return 1;
                        }

                        return 2;
                    }

                    /**
                     * @template U
                     * @param U $u
                     */
                    function notFalse($u): int {
                        if ($u !== false) {
                            return 1;
                        }

                        return 2;
                    }

                    /**
                     * @template U of scalar
                     * @param U $u
                     */
                    function scalarBound($u): void {
                        if ($u !== true) {
                            echo 1;
                        }
                    }

                    /**
                     * @template T
                     * @template U of T
                     * @param U $u
                     */
                    function boundOfAMixedTemplate($u): void {
                        if ($u !== true) {
                            echo 1;
                        }
                    }',
            ],
            'notIdenticalToACallOfSeveralLiteralsDoesNotExcludeTheSharedOne' => [
                'code' => '<?php
                    /** @return "draft"|"sent" */
                    function lastStatus(): string {
                        return random_int(0, 1) ? "draft" : "sent";
                    }

                    /** @param "draft"|"paid" $status */
                    function f(string $status): void {
                        if ($status === lastStatus()) {
                            return;
                        }

                        if ($status === "draft") {
                            echo "still a draft";
                        }
                    }',
            ],
            'callOfSeveralLiteralsNotIdenticalToAValueDoesNotExcludeTheSharedOne' => [
                'code' => '<?php
                    /** @return "draft"|"sent" */
                    function lastStatus(): string {
                        return random_int(0, 1) ? "draft" : "sent";
                    }

                    /** @param "draft"|"paid" $status */
                    function f(string $status): void {
                        if (lastStatus() === $status) {
                            return;
                        }

                        if ($status === "draft") {
                            echo "still a draft";
                        }
                    }',
            ],
            'notIdenticalToACallOfARangeDoesNotExcludeTheSharedLiteral' => [
                'code' => '<?php
                    /** @return int<0, 5>|"none" */
                    function level(): int|string {
                        return random_int(0, 1) ? random_int(0, 5) : "none";
                    }

                    /** @param 3|"max" $value */
                    function f(int|string $value): void {
                        if ($value === level()) {
                            return;
                        }

                        /** @psalm-check-type-exact $value = 3|"max" */
                        echo $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIdenticalToACallOfOneLiteralExcludesIt' => [
                'code' => '<?php
                    /** @return "draft" */
                    function firstStatus(): string {
                        return "draft";
                    }

                    /** @param "draft"|"paid" $status */
                    function f(string $status): void {
                        if ($status === firstStatus()) {
                            return;
                        }

                        /** @psalm-check-type-exact $status = "paid" */
                        echo $status;
                    }',
            ],
            'offsetNotIdenticalToAPropertyOfOneLiteralExcludesIt' => [
                'code' => '<?php
                    final class Order {
                        /** @var "draft" */
                        public string $status = "draft";
                    }

                    function order(): Order {
                        return new Order();
                    }

                    /** @param array{status: "draft"|"paid"} $row */
                    function f(array $row): void {
                        if ($row["status"] === order()->status) {
                            return;
                        }

                        /** @psalm-check-type-exact $row = array{status: "paid"} */
                        echo $row["status"];
                    }',
            ],
            'propertyOfOneLiteralNotIdenticalToAnOffsetExcludesIt' => [
                'code' => '<?php
                    final class Order {
                        /** @var "draft" */
                        public string $status = "draft";
                    }

                    function order(): Order {
                        return new Order();
                    }

                    /** @param array{status: "draft"|"paid"} $row */
                    function f(array $row): void {
                        if (order()->status === $row["status"]) {
                            return;
                        }

                        /** @psalm-check-type-exact $row = array{status: "paid"} */
                        echo $row["status"];
                    }',
            ],
            'notIdenticalToAVariableOfSeveralLiteralsExcludesTheSharedOneOnceTheVariableIsKnown' => [
                'code' => '<?php
                    /**
                     * @param "draft"|"paid" $a
                     * @param "draft"|"sent" $b
                     */
                    function f(string $a, string $b): void {
                        if ($a === $b) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = "draft"|"paid" */
                        echo $a;

                        if ($b === "draft") {
                            /** @psalm-check-type-exact $a = "paid" */
                            echo $a;
                        }
                    }',
            ],
            'coalesceInAnElseIfAfterACountCondition' => [
                'code' => '<?php
                    /** @param list<?int> $list */
                    function first(array $list): ?int {
                        if (count($list) > 2) {
                            return null;
                        } elseif (($list[0] ?? null) !== null) {
                            return 0;
                        }

                        return null;
                    }',
            ],
            'negatedIsResourceOnResourceOrTemplateIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param resource|T $x
                     */
                    function f($x): void {
                        if (!is_resource($x)) {}
                    }',
            ],
            'negatedIsResourceOnUnboundedTemplateIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function f($x): void {
                        if (!is_resource($x)) {}
                    }',
            ],
            'redundantCheckOfAnArrayKeepsWhatIsKnownOfItsItems' => [
                'code' => '<?php
                    /** @param array<string, ?string> $a */
                    function f(array $a, string $k): string {
                        return isset($a[$k]) && is_array($a) ? $a[$k] : "";
                    }

                    /** @param array<string, ?string> $a */
                    function g(array $a, string $k): string {
                        return isset($a[$k]) && is_countable($a) ? $a[$k] : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'RedundantConditionGivenDocblockType'],
            ],
            'redundantCheckOfAnItemSaysThatTheArrayHasIt' => [
                'code' => '<?php
                    /** @param array{k: string, ...} $x */
                    function needsK(array $x): void { echo $x["k"]; }

                    /** @param array<string, string> $a */
                    function notNull(array $a): void {
                        if ($a["k"] !== null) { needsK($a); }
                    }

                    /** @param array<string, string> $a */
                    function isString(array $a): void {
                        if (is_string($a["k"])) { needsK($a); }
                    }

                    /** @param list<string> $l */
                    function firstItem(array $l): void {
                        if ($l[0] !== null) {
                            /** @psalm-check-type-exact $l = non-empty-list<string> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'RedundantConditionGivenDocblockType'],
            ],
            'comparisonThatNarrowsNothingKeepsWhatIsKnownOfTheObject' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class A {
                        public function __construct(private ?string $x) {}
                        public function getX(): ?string { return $this->x; }
                    }

                    function f(A $a, object $o): string {
                        return $a->getX() !== null && $a === $o ? $a->getX() : "";
                    }

                    /**
                     * @template T of A
                     * @param T $a
                     */
                    function g($a, object $o): string {
                        return $a->getX() !== null && $a === $o ? $a->getX() : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'redundantNegatedAssertionOnATemplateKeepsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function f($x) {
                        if (!is_bool($x)) {
                            return $x;
                        }

                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'redundantNegatedTypeCheckOnATemplateKeepsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function notArray($x) {
                        if (!is_array($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function notString($x) {
                        if (!is_string($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function notObject($x) {
                        if (!is_object($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of string
                     * @param T $x
                     * @return T
                     */
                    function notInt($x) {
                        if (!is_int($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of int
                     * @param T $x
                     * @return T
                     */
                    function notFloat($x) {
                        if (!is_float($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $x
                     * @return T
                     */
                    function notNumeric($x) {
                        if (!is_numeric($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $x
                     * @return T
                     */
                    function notScalar($x) {
                        if (!is_scalar($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'isScalarOnNullCoalesceWithStringableIsNotRedundant' => [
                'code' => '<?php
                    function f(?string $x, Stringable|int $d): void {
                        if (is_scalar($x ?? $d)) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedTypeCheckOnAUnionWithATemplateKeepsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T|array<T> $x
                     * @return T
                     */
                    function f($x) {
                        if (!is_array($x)) {
                            return $x;
                        }
                        throw new Exception();
                    }',
            ],
            'notNullAfterAnIssetOfAnArrayAccessOffsetOrAMagicPropertyIsNotRedundant' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, mixed> */
                    final class Bundle implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        public function offsetGet(mixed $offset): mixed {
                            return null;
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class Magic {
                        public function __isset(string $name): bool {
                            return true;
                        }

                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    function fromBundle(Bundle $bundle): string {
                        if (isset($bundle["key"]) && $bundle["key"] !== null) {
                            return "set";
                        }

                        return "unset";
                    }

                    function fromMagic(Magic $magic): string {
                        if (isset($magic->name) && $magic->name !== null) {
                            return "set";
                        }

                        return "unset";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'ctypeCheckOfNumericStringExpressionIsNotRedundant' => [
                'code' => <<<'PHP'
                    <?php
                    function negated(int $id): void {
                        if (!ctype_digit("$id")) {
                            throw new InvalidArgumentException("Bad id $id");
                        }
                    }

                    function positive(int $id): void {
                        if (ctype_digit("$id")) {
                            echo "non-negative";
                        }
                    }

                    function lower(): void {
                        if (ctype_lower("abc" . rand())) {
                            echo "lower";
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedInstanceofOfAGenericSubclassOnAnInterfaceWithTemplateArguments' => [
                'code' => '<?php
                    /**
                     * @template K as array-key
                     * @implements Iterator<K, mixed>
                     */
                    abstract class Rows implements Iterator {}

                    /**
                     * @template K as array-key
                     */
                    final class Holder {
                        /** @param Iterator<K, mixed> $source */
                        public function __construct(private readonly Iterator $source) {}

                        /** @return Rows<K> */
                        public function rows(): Rows {
                            $source = $this->source;
                            if (!$source instanceof Rows) {
                                throw new Exception();
                            }
                            return $source;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofThenPropertyOfATemplateParamNarrowedBefore' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Branch implements Node {
                        public bool $open = false;
                    }

                    /**
                     * @template T as Node
                     * @param T $node
                     */
                    function visit(Node $node): void {
                        if ($node instanceof Leaf) {
                            return;
                        }
                        if ($node instanceof Branch && $node->open) {
                            echo "open";
                        }
                    }',
            ],
            'ignoreIssueAndAssign' => [
                'code' => '<?php
                    function foo(): stdClass {
                        return new stdClass;
                    }

                    $b = null;

                    foreach ([0, 1] as $i) {
                        $a = foo();

                        if (!empty($a)) {
                            $b = $a;
                        }
                    }',
                'assertions' => [
                    '$b' => 'stdClass',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'byrefNoRedundantCondition' => [
                'code' => '<?php
                    /**
                     * @param int $min ref
                     * @param int $other
                     */
                    function testmin(&$min, int $other): void {
                        if (is_null($min)) {
                            $min = 3;
                        } elseif (!is_int($min)) {
                            $min = 5;
                        } elseif ($min < $other) {
                            $min = $other;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'RedundantConditionGivenDocblockType',
                    'DocblockTypeContradiction',
                ],
            ],
            'assignmentInIf' => [
                'code' => '<?php
                    function test(int $x = null): int {
                        if (!$x && !($x = rand(0, 10))) {
                            echo "Failed to get non-empty x\n";
                            return -1;
                        }
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'RiskyTruthyFalsyComparison',
                    'DeprecatedSyntax',
                ],
            ],
            'noRedundantConditionAfterAssignment' => [
                'code' => '<?php
                    /** @param int $i */
                    function foo($i): void {
                        /** @psalm-suppress RedundantConditionGivenDocblockType */
                        if ($i !== null) {
                            /** @psalm-suppress RedundantCastGivenDocblockType */
                            $i = (int) $i;

                            if ($i) {}
                        }
                    }',
                'assertions' => [],
            ],
            'noRedundantConditionForAnUnchangedArgumentInStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function foo(array $type): void {
                        if (count($type) && is_object($type[0]) && rand(0, 1) && rand(0, 1)) {
                            return;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'noRedundantConditionForAnUnchangedPropertyArgumentInStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Bag {
                        /** @var array<int, mixed> */
                        public array $items = [];
                    }

                    function foo(Bag $bag): void {
                        if (count($bag->items) && is_object($bag->items[0]) && rand(0, 1) && rand(0, 1)) {
                            return;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'noRedundantConditionAfterDocblockTypeNullCheck' => [
                'code' => '<?php
                    class A {
                        /** @var ?int */
                        public $foo;
                    }
                    class B {}

                    /**
                     * @param  A|B $i
                     */
                    function foo($i): void {
                        if (empty($i)) {
                            return;
                        }

                        switch (get_class($i)) {
                            case A::class:
                                if ($i->foo !== null) {}
                                break;

                            default:
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'noRedundantConditionTypeReplacementWithDocblock' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return A
                     */
                    function getA() {
                        return new A();
                    }

                    $maybe_a = rand(0, 1) ? new A : null;

                    if ($maybe_a === null) {
                        $maybe_a = getA();
                    }

                    if ($maybe_a === null) {}',
                'assertions' => [],
                'ignored_issues' => [
                    'DocblockTypeContradiction',
                ],
            ],
            'noRedundantConditionAfterPossiblyNullCheck' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = "hello";
                    }

                    if ($a) {}',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedGlobalVariable'],
            ],
            'noRedundantConditionAfterFromDocblockRemoval' => [
                'code' => '<?php
                    class A {
                        public function foo(): bool {
                            return (bool) rand(0, 1);
                        }
                        public function bar(): bool {
                            return (bool) rand(0, 1);
                        }
                    }

                    /** @return A */
                    function makeA() {
                        return new A;
                    }

                    $a = makeA();

                    if ($a === null) {
                        exit;
                    }

                    if ($a->foo() || $a->bar()) {}',
                'assertions' => [],
                'ignored_issues' => [
                    'DocblockTypeContradiction',
                ],
            ],
            'noEmptyUndefinedArrayVar' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      /** @psalm-suppress UndefinedGlobalVariable */
                      $a = $b[0];
                    } else {
                      $a = null;
                    }
                    if ($a) {}',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'RiskyTruthyFalsyComparison'],
            ],
            'noComplaintWithIsNumericThenIsEmpty' => [
                'code' => '<?php
                    function takesString(string $s): void {
                      if (!is_numeric($s) || empty($s)) {}
                    }',
            ],
            'noRedundantConditionOnTryCatchVars' => [
                'code' => '<?php
                    function trycatch(): void {
                        $value = null;
                        try {
                            if (rand() % 2 > 0) {
                                throw new RuntimeException("Failed");
                            }
                            $value = new stdClass();
                            if (rand() % 2 > 0) {
                                throw new RuntimeException("Failed");
                            }
                        } catch (Exception $e) {
                            if ($value) {
                                var_export($value);
                            }
                        }

                        if ($value) {}
                    }',
            ],
            'noRedundantConditionInFalseCheck' => [
                'code' => '<?php
                    $ch = curl_init();
                    if (!$ch) {}',
            ],
            'noRedundantConditionInForCheck' => [
                'code' => '<?php
                    class Node
                    {
                        /** @var Node|null */
                        public $next;

                        public function iterate(): void
                        {
                            for ($node = $this; $node !== null; $node = $node->next) {}
                        }
                    }',
            ],
            'noRedundantConditionComparingBool' => [
                'code' => '<?php
                    function getBool(): bool {
                      return (bool)rand(0, 1);
                    }

                    function takesBool(bool $b): void {
                      if ($b === getBool()) {}
                    }',
            ],
            'evaluateElseifProperly' => [
                'code' => '<?php
                    /** @param string $str */
                    function foo($str): int {
                      if (is_null($str)) {
                        return 1;
                      } else if (strlen($str) < 1) {
                        return 2;
                      }
                      return 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'DocblockTypeContradiction',
                    'RedundantConditionGivenDocblockType',
                ],
            ],
            'evaluateArrayCheck' => [
                'code' => '<?php
                    function array_check(): void {
                        $data = ["f" => false];
                        while (rand(0, 1) > 0 && !$data["f"]) {
                            $data = ["f" => true];
                        }
                    }',
            ],
            'mixedArrayAssignment' => [
                'code' => '<?php
                    /** @param mixed $arr */
                    function foo($arr): void {
                     if ($arr["a"] === false) {
                        /** @psalm-suppress MixedArrayAssignment */
                        $arr["a"] = (bool) rand(0, 1);
                        if ($arr["a"] === false) {}
                      }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess'],
            ],
            'hardPhpTypeAssertionsOnDocblockBoolType' => [
                'code' => '<?php
                    /** @param bool|null $bar */
                    function foo($bar): void {
                        if (!is_null($bar) && !is_bool($bar)) {
                            throw new \Exception("bad");
                        }

                        if ($bar !== null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'hardPhpTypeAssertionsOnDocblockStringType' => [
                'code' => '<?php
                    /** @param string|null $bar */
                    function foo($bar): void {
                        if (!is_null($bar) && !is_string($bar)) {
                            throw new \Exception("bad");
                        }

                        if ($bar !== null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'isObjectAssertionOnDocblockType' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param A|B $a */
                    function foo($a) : void {
                        if (!is_object($a)) {
                            return;
                        }

                        if ($a instanceof A) {

                        } elseif ($a instanceof B) {

                        } else {
                            throw new \Exception("bad");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'DocblockTypeContradiction'],
            ],
            'nullToMixedWithNullCheckWithArraykey' => [
                'code' => '<?php
                    /** @return array<array-key, mixed> */
                    function getStrings(): array {
                        return ["hello", "world", 50];
                    }

                    $a = getStrings();

                    if (is_string($a[0]) && strlen($a[0]) > 3) {}',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'nullToMixedWithNullCheckWithIntKey' => [
                'code' => '<?php
                    /** @return array<int, mixed> */
                    function getStrings(): array {
                        return ["hello", "world", 50];
                    }

                    $a = getStrings();

                    if (is_string($a[0]) && strlen($a[0]) > 3) {}',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'replaceFalseTypeWithTrueConditionalOnMixedEquality' => [
                'code' => '<?php
                    function getData() {
                        return rand(0, 1) ? [1, 2, 3] : false;
                    }

                    $a = false;

                    while ($i = getData()) {
                        if (!$a && $i[0] === 2) {
                            $a = true;
                        }

                        if ($a === false) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MissingReturnType', 'MixedArrayAccess'],
            ],
            'nullCoalescePossiblyUndefined' => [
                'code' => '<?php
                    if (rand(0,1)) {
                        $options = ["option" => true];
                    }

                    $option = $options["option"] ?? false;

                    if ($option !== false) {}',
            ],
            'allowIntValueCheckAfterComparisonDueToOverflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        $x = $x + 1;

                        if (!is_int($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }

                    function bar(int $x) : void {
                        $x = $x + 1;

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'allowIntValueCheckAfterComparisonDueToOverflowInc' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        $x++;

                        if (!is_int($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }

                    function bar(int $x) : void {
                        $x++;

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'allowIntValueCheckAfterComparisonDueToConditionalOverflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        if (rand(0, 1)) {
                            $x = $x + 1;
                        }

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'allowIntValueCheckAfterComparisonDueToUnderflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        $x = $x - 1;

                        if (!is_int($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }

                    function bar(int $x) : void {
                        $x = $x - 1;

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'allowIntValueCheckOfAnExpressionThatMayOverflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        if (is_int($x * 2)) {}
                        if (is_float($x + 1)) {}
                        if (gettype($x - 1) === "double") {}
                    }',
            ],
            'allowIntValueCheckAfterComparisonDueToUnderflowDec' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        $x--;

                        if (!is_int($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }

                    function bar(int $x) : void {
                        $x--;

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'allowIntValueCheckAfterComparisonDueToConditionalUnderflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        if (rand(0, 1)) {
                            $x = $x - 1;
                        }

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
            ],
            'changeStringValue' => [
                'code' => '<?php
                    $concat = "";
                    foreach (["x", "y"] as $v) {
                        if ($concat != "") {
                            $concat .= ", ";
                        }
                        $concat .= "($v)";
                    }',
            ],
            'arrayCanBeEmpty' => [
                'code' => '<?php
                    $x = ["key" => "value"];
                    if (rand(0, 1)) {
                        $x = [];
                    }
                    if ($x) {
                        var_export($x);
                    }',
            ],
            'noRedundantConditionStringNotFalse' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if ($s != false ) {}
                    }',
            ],
            'noRedundantConditionStringNotTrue' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if ($s != true ) {}
                    }',
            ],
            'noRedundantConditionBoolNotFalse' => [
                'code' => '<?php
                    function foo(bool $s) : void {
                        if ($s !== false ) {}
                    }',
            ],
            'noRedundantConditionBoolNotTrue' => [
                'code' => '<?php
                    function foo(bool $s) : void {
                        if ($s !== true ) {}
                    }',
            ],
            'noRedundantConditionNullableBoolIsFalseOrTrue' => [
                'code' => '<?php
                    function foo(?bool $s) : void {
                        if ($s === false ) {} elseif ($s === true) {}
                    }',
            ],
            'noRedundantConditionNullableBoolIsTrueOrFalse' => [
                'code' => '<?php
                    function foo(?bool $s) : void {
                        if ($s === true ) {} elseif ($s === false) {}
                    }',
            ],
            'longElseIfChainNarrowsToTheValuesLeft' => [
                'code' => '<?php
                    function foo(int $i) : string {
                        $s = ["a", "b", "c", "d", "e", "f"][abs($i) % 6];
                        if ($s === "a") {
                            return "1";
                        } elseif ($s === "b") {
                            return "2";
                        } elseif ($s === "c") {
                            return "3";
                        } elseif ($s === "d") {
                            return "4";
                        }
                        /** @psalm-check-type-exact $s = "e"|"f" */
                        return $s;
                    }

                    function bar(string $s) : string {
                        if ($s === "a") {
                            return "1";
                        } elseif ($s === "b") {
                            return "2";
                        } elseif ($s === "c") {
                            return "3";
                        } elseif ($s === "d") {
                            return "4";
                        } elseif ($s !== "e") {
                            return $s;
                        }
                        /** @psalm-check-type-exact $s = "e" */
                        return $s;
                    }',
            ],
            'noRedundantConditionAfterCheckingMixedTwice' => [
                'code' => '<?php
                    function foo($a) : void {
                        $b = $a ? 1 : 0;
                        $c = $a ? 1 : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
            ],
            'notAlwaysTrueBinaryOp' => [
                'code' => '<?php
                    function foo ($a) : void {
                        if (!$a) {}
                        $b = $a && rand(0, 1);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
            ],
            'noRedundantConditionAfterAssertingValue' => [
                'code' => '<?php
                    function foo(string $t, bool $b) : void {
                        if (!$b && $t === "a") {
                            return;
                        }

                        if ($t === "c") {
                            if (!$b && bar($t)) {}
                        }
                    }

                    function bar(string $b) : bool {
                        return true;
                    }',
            ],
            'noRedundantConditionBleed' => [
                'code' => '<?php
                    $foo = getopt("i");
                    $i = $foo["i"];

                    /** @psalm-suppress TypeDoesNotContainNull */
                    if ($i === null) {
                        exit;
                    }

                    if ($i !== array() && $i !== "" && $i !== "0") {}',
            ],
            'emptyWithoutKnowingArrayType' => [
                'code' => '<?php
                    function foo(array $a) : void {
                        if (!empty($a["foo"])) {
                            foreach ($a["foo"] as $key => $_) {
                                if (rand(0, 1)) {
                                    unset($a["foo"][$key]);
                                }
                            }
                            if (empty($a["foo"])) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedArrayOffset'],
            ],
            'emptyKnowingArrayType' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     */
                    function foo(array $a) : void {
                        if (!empty($a["foo"])) {
                            foreach ($a["foo"] as $key => $_) {
                                if (rand(0, 1)) {
                                    unset($a["foo"][$key]);
                                }
                            }
                            if (empty($a["foo"])) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'suppressRedundantConditionAfterAssertNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param array<int> $a
                     */
                    function process(array $a): void {
                        assert(!empty($a));
                        /** @psalm-suppress RedundantConditionGivenDocblockType */
                        assert(is_int($a[0]));
                    }',
            ],
            'allowChecksOnFalsyIf' => [
                'code' => '<?php
                    function foo(?string $s) : string {
                        if ($s == null) {
                            if ($s === null) {}

                            return "hello";
                        } else {
                            return $s;
                        }
                    }',
            ],
            'countOfAnArrayThatIsAlsoACountableObjectIsNotRedundant' => [
                'code' => '<?php
                    /** @param ArrayObject<int, string>|array<never, never> $errors */
                    function negated(ArrayObject|array $errors): string
                    {
                        return !count($errors) ? "none" : "some";
                    }

                    /** @param ArrayObject<int, string>|array<never, never> $errors */
                    function compared(ArrayObject|array $errors): string
                    {
                        return count($errors) === 0 ? "none" : "some";
                    }

                    /** @param ArrayObject<int, string>|non-empty-array<int, string> $errors */
                    function nonEmptyArray(ArrayObject|array $errors): string
                    {
                        return count($errors) > 0 ? "some" : "none";
                    }

                    /** @param ArrayObject<int, string>|list{string, string} $errors */
                    function atLeast(ArrayObject|array $errors): string
                    {
                        return count($errors) >= 2 ? "some" : "none";
                    }

                    /** @param ArrayObject<int, string>|list{string} $errors */
                    function fewerThan(ArrayObject|array $errors): string
                    {
                        return count($errors) < 3 ? "few" : "many";
                    }

                    /** @param Countable|array<never, never> $errors */
                    function countable(Countable|array $errors): string
                    {
                        return count($errors) === 0 ? "none" : "some";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'updateArrayAfterUnset' => [
                'code' => '<?php
                    /**
                     * @param string[] $arr
                     */
                    function foo(string $s) : void {
                        $dict = ["a" => 1];
                        unset($dict[$s]);
                        if (count($dict)) {}
                    }',
            ],
            'updateArrayAfterUnsetInLoop' => [
                'code' => '<?php
                    /**
                     * @param string[] $arr
                     */
                    function foo(array $arr) : void {
                        $dict = ["a" => 1, "b" => 2, "c" => 3];

                        foreach ($arr as $v) {
                            unset($dict[$v]);
                        }

                        if (count($dict)) {}
                    }',
            ],
            'noRedundantConditionWhenAssertingOnIntersection' => [
                'code' => '<?php
                    class A {}
                    interface I {}
                    class AChild extends A implements I {}

                    function isAChild(A $value): ?AChild {
                        if (!$value instanceof I) {
                            return null;
                        }

                        if (!$value instanceof AChild) {
                            return null;
                        }

                        return $value;
                    }',
            ],
            'noRedundantConditionWhenAssertingOnIntersectionFlipped' => [
                'code' => '<?php
                    class A {}
                    interface I {}
                    class AChild extends A implements I {}

                    /** @param I&A $value */
                    function isAChild(I $value): ?AChild {
                        if (!$value instanceof AChild) {
                            return null;
                        }

                        return $value;
                    }',
            ],
            'noRedundantConditionWhenAssertingOnIntersectionOfInterfaces' => [
                'code' => '<?php
                    interface A {}
                    interface I {}
                    class AChild implements I, A {}

                    function isAChild(A $value): ?AChild {
                        if (!$value instanceof I) {
                            return null;
                        }

                        if (!$value instanceof AChild) {
                            return null;
                        }

                        return $value;
                    }',
            ],
            'noRedundantConditionWithUnionOfInterfaces' => [
                'code' => '<?php
                    interface One {}
                    interface Two {}


                    /**
                     * @param One|Two $impl
                     */
                    function a($impl) : void {
                        if ($impl instanceof One && $impl instanceof Two) {
                            throw new \Exception();
                        } elseif ($impl instanceof One) {}
                    }

                    /**
                     * @param One|Two $impl
                     */
                    function b($impl) : void {
                        if ($impl instanceof One && $impl instanceof Two) {
                            throw new \Exception();
                        } else {
                            if ($impl instanceof One) {}
                        }
                    }',
            ],
            'invalidateAfterPostIncrement' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $tokens
                     */
                    function propertyInUse(array $tokens, int $i): bool {
                        if ($tokens[$i] !== 1) {
                            return false;
                        }
                        $i++;
                        if ($tokens[$i] !== 2) {}
                        return false;
                    }',
            ],
            'invalidateAfterAssignOp' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $tokens
                     */
                    function propertyInUse(array $tokens, int $i): bool {
                        if ($tokens[$i] !== 1) {
                            return false;
                        }
                        $i += 1;
                        if ($tokens[$i] !== 2) {}
                        return false;
                    }',
            ],
            'itemKeyAssignedInATernaryBranchMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $b ? ($k = $j) : 'q';
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'itemKeyAssignedInAMatchArmMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, int $i): void {
                        $a = items();
                        $a[$k] = [];
                        $x = match ($i) {
                            1 => ($k = $j),
                            default => 'q',
                        };
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemKeyAssignedInACoalesceFallbackMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, ?string $n): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $n ?? ($k = $j);
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'itemKeyAssignedInACatchMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j): void {
                        $a = items();
                        $a[$k] = [];
                        $x = 'q';

                        try {
                            echo 1;
                        } catch (Exception) {
                            $k = $j;
                        }
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemKeyAssignedInAFinallyMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j): void {
                        $a = items();
                        $a[$k] = [];
                        $x = 'q';

                        try {
                            echo 1;
                        } finally {
                            $k = $j;
                        }
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
            ],
            'itemKeyAssignedInAnIfInAFinallyMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b): void {
                        $a = items();
                        $a[$k] = [];
                        $x = 'q';

                        try {
                            echo 1;
                        } finally {
                            if ($b) {
                                $k = $j;
                            }
                        }
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
            ],
            'itemKeyAssignedInAThreeArmMatchMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, int $i): void {
                        $a = items();
                        $a[$k] = [];
                        $x = match ($i) {
                            1 => 'r',
                            2 => ($k = $j),
                            default => 'q',
                        };
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemKeyAssignedInAChainedCoalesceMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, ?string $n, ?string $m): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $n ?? $m ?? ($k = $j);
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'itemKeyAssignedInANestedTernaryMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b, bool $c): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $b ? ($c ? ($k = $j) : 'r') : 'q';
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'itemKeyAssignedInTheTernaryBranchThatCompletesMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $b ? throw new Exception() : ($k = $j);
                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemKeyPossiblyAssignedInACatchMayHoldAnotherValueAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b): void {
                        $a = items();
                        $a[$k] = [];
                        try {
                            echo 1;
                        } catch (Exception) {
                            if ($b) {
                                $k = $j;
                            }
                        }
                        if (($a[$k] ?? null) === [1]) {
                            echo 'x';
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invalidateAfterAssign' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $tokens
                     */
                    function propertyInUse(array $tokens, int $i): bool {
                        if ($tokens[$i] !== 1) {
                            return false;
                        }
                        $i = $i + 1;
                        if ($tokens[$i] !== 2) {}
                        return false;
                    }',
            ],
            'numericNotString' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function test($value) : void {
                        if (!is_numeric($value)) {
                            throw new Exception("Invalid $value");
                        }
                        if (!is_string($value)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand'],
            ],
            'checkClosedResource' => [
                'code' => '<?php
                    $fp = tmpfile();

                    if ($fp) {
                        echo "foo", "\n";
                    } else {
                        echo "bar", "\n";
                    }

                    echo var_export([$fp, is_resource($fp), !! $fp], true);

                    fclose($fp);',
                'assertions' => [
                    '$fp' => 'closed-resource',
                ],
            ],
            'allowCheckOnReturnTypeUnion' => [
                'code' => '<?php
                    /** @return int|string */
                    function returnsInt() {
                        return rand(0, 1) ? 1 : "hello";
                    }

                    if (is_int(returnsInt())) {}
                    if (!is_int(returnsInt())) {}',
            ],
            'noRedundantConditionInClosureForProperty' => [
                'code' => '<?php
                    class Queue {
                        private bool $closed = false;

                        public function enqueue(string $value): Closure {
                            if ($this->closed) {
                                return function() : void {
                                    if ($this->closed) {}
                                };
                            }

                            return function() : void {};
                        }
                    }',
            ],
            'noRedundantCastAfterCalculation' => [
                'code' => '<?php
                    function x(string $x): int {
                        return (int) (hexdec($x) + 1);
                    }',
            ],
            'unsetArrayWithKnownOffset' => [
                'code' => '<?php
                    function bar(string $f) : void {
                        $filter = rand(0, 1) ? explode(",", $f) : [$f];
                        unset($filter[rand(0, 1)]);
                        if ($filter) {}
                    }',
            ],
            'stringInScalar' => [
                'code' => '<?php
                    /**
                     * @template T of scalar
                     * @param T $value
                     */
                    function normalizeValue(bool|int|float|string $value): void
                    {
                        assert(is_string($value));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'NumericCanBeFalsy' => [
                'code' => '<?php
                    function test(string|int|float|bool $value): bool {
                        if (is_numeric($value) || $value === true) {
                            if ($value === true || (int) $value !== 0) {
                                return true;
                            }
                        }
                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'NumericCanBeNotIntOrNotFloat' => [
                'code' => '<?php
                    /** @param mixed $a */
                    function a($a): void{
                        if (is_numeric($a)) {
                            assert(!is_float($a));
                        }
                    }
                    /** @param mixed $a */
                    function b($a): void{
                        if (is_numeric($a)) {
                            assert(!is_int($a));
                        }
                    }',
            ],
            'alwaysTrueAssignAllowedInsideAND' => [
                'code' => '<?php
                    class A{
                        public function get(): stdClass{ return new stdClass;}
                    }
                    $a = new A();

                    if (($c = $a->get()) && rand(0,1)){


                    }
                    ',
            ],
            'alwaysTrueAssignAllowedInsideOr' => [
                'code' => '<?php
                    class A{
                        public function get(): ?stdClass{ return new stdClass;}
                    }
                    $a = new A();

                    if ($a->get() || ($c = rand(0,1))){


                    }
                    ',
            ],
            'countWithNeverValuesInKeyedArray' => [
                'code' => '<?php
                    /** @var non-empty-array $report_data */
                    $report_data = [];
                    if ( array_key_exists( "A", $report_data ) ) {
                    } elseif ( !empty( $report_data[0]["type"] ) && rand(0,1) ) {
                        if ( rand(0,1) ) {}

                        if ( count( $report_data ) === 1 ) {
                        }
                    }',
            ],
            'countWithNeverValuesInKeyedList' => [
                'code' => '<?php
                    /** @var non-empty-list $report_data */
                    $report_data = [];
                    if ( array_key_exists( 2, $report_data ) ) {
                    } elseif ( !empty( $report_data[0]["type"] ) && rand(0,1) ) {
                        if ( rand(0,1) ) {}

                        if ( count( $report_data ) === 1 ) {
                        }
                    }',
            ],
            'secondFalsyTwiceWithChange' => [
                'code' => '<?php
                    /**
                     * @param array{a?:int,b?:string} $p
                     */
                    function f(array $p) : void {
                        if (!$p) {
                            throw new RuntimeException("");
                        }
                        if (rand(0, 1)) {
                            unset($p["a"]);
                        }
                        assert(!!$p);
                    }',
            ],
            'isSubclassOfIsFalseForTheClassItself' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    final class C extends B {}

                    function negated(A $x): void {
                        if (!is_subclass_of($x, A::class)) {
                            /** @psalm-check-type-exact $x = A */;
                        }
                    }

                    function positive(A $x): void {
                        if (is_subclass_of($x, A::class)) {
                            /** @psalm-check-type-exact $x = A */;
                        } else {
                            /** @psalm-check-type-exact $x = A */;
                        }
                    }

                    final class D {}

                    /** @param D|C $x */
                    function onlyTheSubclassesGo(object $x): void {
                        if (!is_subclass_of($x, B::class)) {
                            /** @psalm-check-type-exact $x = D */;
                        }
                    }

                    class_alias(A::class, "AliasOfA");

                    function aliasOfTheClass(A $x): void {
                        if (!is_subclass_of($x, AliasOfA::class)) {
                            /** @psalm-check-type-exact $x = A */;
                        }
                    }

                    function dateTime(DateTimeInterface $d): void {
                        if (!is_subclass_of($d, DateTime::class)) {
                            /** @psalm-check-type-exact $d = DateTimeInterface */;
                        }
                    }

                    abstract class Shape {}

                    /** @param class-string<Shape> $s */
                    function nameOfAnAbstractClass(string $s): void {
                        if (!is_subclass_of($s, Shape::class)) {
                            /** @psalm-check-type-exact $s = class-string<Shape> */;
                        }
                    }

                    /** @template T of A */
                    final class Box {
                        /** @param T $x */
                        public function f(A $x): void {
                            if (!is_subclass_of($x, A::class)) {
                                /** @psalm-check-type-exact $x = T */;
                            }
                        }
                    }',
            ],
            'isSubclassOfIsFalseForAnEnumCaseOfTheEnum' => [
                'code' => '<?php
                    enum E {
                        case One;
                    }

                    $x = E::One;
                    if (!is_subclass_of($x, E::class)) {
                        /** @psalm-check-type-exact $x = E::One */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofOfAMoreSpecificTypeIsNotRedundant' => [
                'code' => '<?php
                    interface I {}
                    interface J extends I {}
                    class C {}
                    class B extends C {}

                    function ofInterface(I $o): bool {
                        return $o instanceof J;
                    }

                    function ofClass(C $o): bool {
                        return $o instanceof B;
                    }

                    function ofUnrelatedInterface(C $o): bool {
                        return $o instanceof I;
                    }

                    function ofNullable(?I $o): bool {
                        return $o instanceof I;
                    }',
            ],
            'instanceofOfAClassStringVariableNarrowsToItsBound' => [
                'code' => '<?php
                    interface I {}

                    /** @param class-string<I> $c */
                    function f(object $o, string $c): ?I {
                        $a = $o instanceof $c ? $o : null;

                        return $a;
                    }',
            ],
            'instanceofOfAClassStringVariableDoesNotNarrowTheElseBranch' => [
                'code' => '<?php
                    class C {}

                    /** @param class-string<C> $c */
                    function f(C $o, string $c): void {
                        if ($o instanceof $c) {
                            $a = $o;
                        } else {
                            $b = $o;
                        }

                        $x = $o instanceof $c ? $o : null;
                        $y = $o instanceof $c ? null : $o;
                    }

                    /** @param class-string<C> $c */
                    function g(C $o, string $c): C {
                        if ($o instanceof $c) {
                            return $o;
                        }

                        return $o;
                    }',
            ],
            'instanceofOfAClassStringVariableIsNeverRedundant' => [
                'code' => '<?php
                    interface I {}
                    class C {}
                    final class B extends C {}
                    final class D extends C {}

                    /** @param class-string<C> $c */
                    function ofClass(C $o, string $c): void {
                        if ($o instanceof $c) {
                            echo "yes";
                        }
                    }

                    /** @param class-string<I> $c */
                    function ofInterface(I $o, string $c): void {
                        if ($o instanceof $c) {
                            echo "yes";
                        }
                    }

                    /**
                     * @template T of C
                     * @param class-string<T> $c
                     */
                    function ofTemplate(C $o, string $c): void {
                        if ($o instanceof $c) {
                            echo "yes";
                        }
                    }

                    ofClass(new B(), D::class);',
            ],
            'instanceofOfATemplateClassStringVariableIsNeverRedundant' => [
                'code' => '<?php
                    /** @template T of object */
                    final class TypedCollection
                    {
                        /** @var class-string<T> */
                        private string $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class)
                        {
                            $this->class = $class;
                        }

                        /** @param T $item */
                        public function add(object $item): void
                        {
                            if (!$item instanceof $this->class) {
                                throw new InvalidArgumentException("Expected " . $this->class);
                            }
                        }
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @param class-string<T> $class
                     * @return T
                     */
                    function checked(object $object, string $class): object
                    {
                        if ($object instanceof $class) {
                            return $object;
                        }

                        throw new InvalidArgumentException("Expected " . $class . ", got " . get_class($object));
                    }',
            ],
            'instanceofOfATemplateClassStringVariableKeepsTheElseBranch' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param class-string<T> $class
                     */
                    function f(object $object, string $class): void {
                        if (!$object instanceof $class) {
                            $a = $object;
                            return;
                        }
                    }',
            ],
            'isAOfATemplateClassStringKeepsTheElseBranch' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $a
                     * @param class-string<T> $class
                     */
                    function f(string $a, string $class): void {
                        if (is_a($a, $class, true)) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = class-string<T> */;
                    }

                    /**
                     * @template T of object
                     * @param class-string<T>|int $a
                     * @param class-string<T> $class
                     */
                    function withAnotherType(string|int $a, string $class): void {
                        if (!is_a($a, $class, true)) {
                            /** @psalm-check-type-exact $a = class-string<T>|int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignedArrayOffsetNarrowedByLongChain' => [
                'code' => '<?php
                    /** @param array<int, string|int> $arr */
                    function foo(array $arr): void {
                        if (($y = $arr)
                            && is_string($y[0])
                            && $y[0] !== ""
                            && $y[0] !== "a"
                        ) {
                            echo $y[0];
                        }
                    }',
            ],
            'assignedPropertyNarrowedByLongChain' => [
                'code' => '<?php
                    final class Leaf { public ?Leaf $next = null; }
                    final class Mid { public ?Leaf $leaf = null; }
                    final class Root { public ?Mid $mid = null; }

                    function make(): ?Root {
                        return null;
                    }

                    function foo(): void {
                        if (($root = make())
                            && $root->mid instanceof Mid
                            && $root->mid->leaf !== null
                            && $root->mid->leaf->next !== null
                            && $root->mid->leaf->next->next === null
                        ) {
                            echo "ok";
                        }
                    }',
            ],
            'countedArrayOffsetNarrowedByLongChain' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Node {
                        /** @var list<Node|Ret>|null */
                        public ?array $stmts = null;
                    }
                    final class Ret {
                        public ?Node $expr = null;
                    }

                    function foo(Node $stmt): void {
                        if ($stmt->stmts
                            && count($stmt->stmts) === 1
                            && $stmt->stmts[0] instanceof Ret
                            && $stmt->stmts[0]->expr instanceof Node
                            && $stmt->stmts[0]->expr->stmts !== null
                        ) {
                            echo "ok";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.1',
            ],
            'issetOfAnOffsetOfANullableShapeAfterAnotherOffsetIsAssigned' => [
                'code' => '<?php
                    /** @param array{y: int}|null $a */
                    function f(?array $a): int {
                        $a["x"] = 1;
                        return $a["y"] ?? 0;
                    }',
            ],
            'issetOfAnArrayOffsetThatMayBeUnset' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @param array<string, string> $map
                     * @param array{a: string, b?: string} $shape
                     * @param non-empty-list<string> $nonEmptyList
                     * @param array{a: ?string} $nullable
                     */
                    function f(array $list, array $map, array $shape, array $nonEmptyList, array $nullable, string $str): void {
                        $a = $list[0] ?? "";
                        $b = $map["k"] ?? "";
                        $c = $shape["b"] ?? "";
                        $d = $nonEmptyList[1] ?? "";
                        $e = $nullable["a"] ?? "";
                        $f = $str[0] ?? "";
                        $g = $shape["a"] === "x" ? $shape["b"] ?? "" : "";
                        $h = isset($map["k"]) ? $map["k"] : "";
                        $i = $_GET["x"] ?? "";
                        $j = $_SERVER["REQUEST_METHOD"] ?? "";
                    }

                    /** @param list<non-empty-list<string>> $rows */
                    function g(array $rows): string {
                        return $rows[0][0] ?? "";
                    }',
            ],
            'issetOfAnArrayOffsetOfSomethingThatMayNotBeAnArray' => [
                'code' => '<?php
                    /**
                     * @param ?array{k: string} $nullable
                     * @param array{k: string}|false $falsable
                     * @param array{k: string}|string $string
                     */
                    function f(?array $nullable, $falsable, $string): void {
                        $a = $nullable["k"] ?? "";
                        $b = $falsable["k"] ?? "";
                        $c = $string["k"] ?? "";
                        $d = isset($nullable["k"]) ? $nullable["k"] : "";
                    }

                    function g(): string {
                        $error = error_get_last();

                        return $error["message"] ?? "unknown error";
                    }

                    function h(): string {
                        global $argv;

                        return $argv[0] ?? "";
                    }',
            ],
            'issetOfAnArrayOffsetAfterItWasRemovedOrReplaced' => [
                'code' => '<?php
                    function f(): void {
                        $c = ["x" => 1];
                        foreach ([1, 2] as $_) {
                            echo $c["x"] ?? 0;
                            unset($c["x"]);
                        }

                        $d = ["x" => 1];
                        removeX($d);
                        $e = $d["x"] ?? 0;
                    }

                    /** @param array<string, int> $a */
                    function removeX(array &$a): void {
                        unset($a["x"]);
                    }',
            ],
            'issetOfAnArrayOffsetThatWasReadBefore' => [
                'code' => '<?php
                    /** @param array<string, string> $map */
                    function f(array $map): string {
                        $a = $map["k"];

                        return $a . ($map["k"] ?? "");
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedStringArrayOffset'],
            ],
            'issetOfAnArrayOffsetOfAVariableAssignedInTheCondition' => [
                'code' => '<?php
                    function f(string $s): string {
                        if (preg_match("/^(?:(a*)(b*)|c)$/", $s, $m) !== 1 || !isset($m[1]) || $m[1] === "") {
                            return "";
                        }

                        return $m[1];
                    }

                    function g(string $s): string {
                        if (preg_match("/^(?:(a*)(b*)|c)$/", $s, $m) && isset($m[1]) && isset($m[2]) && $m[2] !== "") {
                            return $m[1];
                        }

                        return "";
                    }',
            ],
            'issetOfAnArrayOffsetOfAnArrayAccessObject' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, string> $o */
                    function f(ArrayAccess $o): string {
                        return $o["k"] ?? "";
                    }',
            ],
            'pathBelowAVariablePassedToCountInAnAndChainIsNotRedundant' => [
                'code' => '<?php
                    declare(strict_types=1);

                    abstract class Expr {}
                    final class Variable extends Expr {}
                    final class Prop extends Expr {
                        public ?Expr $var = null;
                    }
                    abstract class Stmt {}
                    final class Return_ extends Stmt {
                        public ?Expr $expr = null;
                    }
                    final class Method {
                        /** @var Stmt[]|null */
                        public ?array $stmts = null;
                    }

                    function f(Method $stmt): bool {
                        if ($stmt->stmts
                            && count($stmt->stmts) === 1
                            && $stmt->stmts[0] instanceof Return_
                            && $stmt->stmts[0]->expr instanceof Prop
                            && $stmt->stmts[0]->expr->var instanceof Variable
                        ) {
                            return true;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'pathBelowAnAssignedVariableInAnAndChainIsNotRedundant' => [
                'code' => '<?php
                    /** @return array{x: int|null}|null */
                    function f(): ?array {
                        return null;
                    }

                    function g(bool $c): bool {
                        if (($b = f()) && $b["x"] !== null && $b["x"] > 0 && $c) {
                            return true;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'pathBelowAnAssignedVariableInAnOrChainIsNotRedundant' => [
                'code' => '<?php
                    /** @return array{x: int|null}|null */
                    function f(): ?array {
                        return null;
                    }

                    function g(bool $c): bool {
                        if (!($b = f()) || $b["x"] === null || $b["x"] < 0 || $c) {
                            return false;
                        }

                        return true;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'identicalComparisonOfAListWithAShapeWhoseGapItCanFill' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $list
                     * @param array{0: int, 2: int, ...<int, int>} $shape
                     */
                    function f(array $list, array $shape): bool {
                        return $list === $shape;
                    }

                    /**
                     * @param non-empty-list<int> $list
                     * @param array{0: int, 1?: int, 2: int} $shape
                     */
                    function g(array $list, array $shape): bool {
                        return $list === $shape;
                    }',
            ],
            'issetOfAnOffsetWhoseKeyTheConditionChanges' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a, int $i): void {
                        if (isset($a[$i]) && ++$i && isset($a[$i])) {
                            echo "if";
                        }
                    }',
            ],
            'issetOfAnOffsetWhoseKeyTheConditionChangesInATernary' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a, int $i): int {
                        return isset($a[$i]) && ++$i && isset($a[$i]) ? 1 : 2;
                    }',
            ],
            'issetOfAnOffsetWhoseKeyTheConditionChangesInAnElseif' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a, int $i, bool $b): void {
                        if ($b) {
                            echo "if";
                        } elseif (isset($a[$i]) && ++$i && isset($a[$i])) {
                            echo "elseif";
                        }
                    }',
            ],
            'propertyThatAMethodCalledInTheConditionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function reset(): bool {
                            $this->n = 0;
                            return true;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && $c->reset() && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyThatAMethodCalledBeforeTheConditionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function reset(): void {
                            $this->n = 0;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n) {
                            $c->reset();

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
            ],
            'propertyThatAPrivateMethodOfTheMethodCalledWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function resetIndirect(): bool {
                            $this->doReset();
                            return true;
                        }

                        private function doReset(): void {
                            $this->n = 0;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && $c->resetIndirect() && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyThatAPrivateMethodOfTheMethodCalledWritesHasItsDeclaredTypeAfterTheCall' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function resetIndirect(): void {
                            $this->doReset();
                        }

                        private function doReset(): void {
                            $this->n = 0;
                        }
                    }

                    $c = new Counter();
                    $c->n = 1;
                    $c->resetIndirect();
                    $n = $c->n;',
                'assertions' => [
                    '$n===' => 'int',
                ],
            ],
            'propertyThatAMethodOfTheParentWritesThroughAChainOfCalls' => [
                'code' => '<?php
                    class Base {
                        public int $n = 1;

                        protected function viaChain(): void {
                            $this->step();
                        }

                        private function step(): void {
                            $this->doReset();
                        }

                        protected function doReset(): void {
                            $this->n = 0;
                        }
                    }

                    final class Child extends Base {
                        public function viaParent(): bool {
                            parent::doReset();
                            return true;
                        }

                        public function viaSelf(): bool {
                            self::viaChain();
                            return true;
                        }
                    }

                    function f(Child $c): void {
                        if ($c->n && $c->viaParent() && $c->n) {
                            echo "if";
                        }

                        if ($c->n && $c->viaSelf() && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyThatMethodsCallingEachOtherWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function ping(): bool {
                            return $this->pong();
                        }

                        public function pong(): bool {
                            if ($this->m) {
                                $this->m = 0;
                                return $this->ping();
                            }

                            $this->n = 0;
                            return true;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && $c->ping() && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyOfAnArgumentThatAFunctionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetC(Counter $c): bool {
                        $c->n = 0;
                        return true;
                    }

                    function f(Counter $c): void {
                        if ($c->n && resetC($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n) {
                            resetC($c);

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
            ],
            'propertyOfAnObjectCastFromAnArrayThatACallWritesIsNotTheTypeItWasCreatedWith' => [
                'code' => '<?php
                    function write(stdClass $s): void {
                        $s->r = "x";
                    }

                    function writeItem(stdClass $s): void {
                        $s->items[] = "x";
                    }

                    $s = (object) ["r" => [], "items" => [], "m" => 0];
                    write($s);
                    writeItem($s);
                    $r = $s->r;
                    $items = $s->items;
                    $m = $s->m;',
                'assertions' => [
                    '$r===' => 'mixed',
                    '$items===' => 'mixed',
                    '$m===' => '0',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAssignment'],
            ],
            'propertyOfAnObjectCastFromAnArrayHeldByAPropertyThatAPrivateMethodWrites' => [
                'code' => '<?php
                    final class Dumper {
                        private stdClass $state;

                        public function __construct() {
                            $this->state = new stdClass();
                        }

                        public function dump(): string {
                            $this->state = (object) ["regex" => []];
                            $this->writeRegex();

                            return $this->state->regex . "y";
                        }

                        private function writeRegex(): void {
                            $this->state->regex = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand'],
            ],
            'propertyOfADeclaredObjectShapeThatAFunctionWritesHasItsDeclaredType' => [
                'code' => '<?php
                    /** @param object{r: array} $s */
                    function write(object $s): void {
                        $s->r = [1];
                    }

                    /** @param object{r: array} $s */
                    function f(object $s): array {
                        write($s);

                        return $s->r;
                    }',
            ],
            'propertyOfAnArgumentThatAMethodOfAnotherObjectWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    final class Other {
                        public function resetIt(Counter $c): bool {
                            $c->n = 0;
                            return true;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && (new Other)->resetIt($c) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyOfAnArgumentThatAStaticMethodOrAConstructorWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    final class Resetter {
                        public function __construct(Counter $c) {
                            $c->n = 0;
                        }

                        public static function reset(Counter $c): bool {
                            $c->n = 0;
                            return true;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && Resetter::reset($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n) {
                            new Resetter($c);

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
            ],
            'propertyOfANamedArgumentThatAFunctionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetSecond(Counter $a, Counter $b): bool {
                        $b->n = 0;
                        return true;
                    }

                    function f(Counter $c, Counter $d): void {
                        if ($c->n && resetSecond(b: $c, a: $d) && $c->n) {
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAnArgumentThatAFunctionPassesToAWriter' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetC(Counter $c): bool {
                        $c->n = 0;
                        return true;
                    }

                    function outer(Counter $c): bool {
                        resetC($c);
                        return true;
                    }

                    function outerOuter(Counter $c): bool {
                        return outer($c);
                    }

                    function f(Counter $c): void {
                        if ($c->n && outer($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && outerOuter($c) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyOfAnArgumentThatAMethodCalledOnItWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function resetSelf(): void {
                            $this->n = 0;
                        }

                        public function resetIndirect(): void {
                            $this->doReset();
                        }

                        private function doReset(): void {
                            $this->n = 0;
                        }
                    }

                    function viaMethod(Counter $c): bool {
                        $c->resetSelf();
                        return true;
                    }

                    function viaIndirectMethod(Counter $c): bool {
                        $c->resetIndirect();
                        return true;
                    }

                    function f(Counter $c): void {
                        if ($c->n && viaMethod($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && viaIndirectMethod($c) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyThatAMethodWritesByPassingThisToAFunction' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function reset(): void {
                            resetCounter($this);
                        }

                        public function resetNamed(): void {
                            resetCounter(c: $this);
                        }

                        public function resetIndirect(): void {
                            $this->reset();
                        }
                    }

                    function resetCounter(Counter $c): void {
                        $c->n = 0;
                    }

                    function viaMethod(Counter $c): bool {
                        $c->reset();
                        return true;
                    }

                    function f(Counter $c): void {
                        if ($c->n) {
                            $c->reset();

                            if ($c->n) {
                                echo "if";
                            }
                        }

                        if ($c->n) {
                            $c->resetNamed();

                            if ($c->n) {
                                echo "if";
                            }
                        }

                        if ($c->n) {
                            $c->resetIndirect();

                            if ($c->n) {
                                echo "if";
                            }
                        }

                        if ($c->n && viaMethod($c) && $c->n) {
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyThatAMethodCalledInAClosureWritesByPassingThisToAFunction' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function reset(): void {
                            resetCounter($this);
                        }
                    }

                    function resetCounter(Counter $c): void {
                        $c->n = 0;
                    }

                    function f(Counter $c): void {
                        $f = function () use ($c): void {
                            $c->reset();
                        };

                        if ($c->n) {
                            $f();

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAnArgumentThatAStaticMethodCalledOnTheClassOfAParameterWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    final class Resetter {
                        public static function reset(Counter $c): void {
                            $c->n = 0;
                        }
                    }

                    function viaStaticMethod(Resetter $r, Counter $c): bool {
                        $r::reset($c);
                        return true;
                    }

                    function f(Resetter $r, Counter $c): void {
                        if ($c->n && viaStaticMethod($r, $c) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyOfAnArgumentThatAMethodOfTheParentClassWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    class Grand {
                        public function reset(Counter $c): bool {
                            $c->n = 0;
                            return true;
                        }
                    }

                    class Base extends Grand {
                        public function __construct(Counter $c) {
                            $c->n = 0;
                        }

                        public static function staticReset(Counter $c): bool {
                            $c->n = 0;
                            return true;
                        }
                    }

                    final class Child extends Base {
                        public function __construct(Counter $c) {
                            parent::__construct($c);
                        }

                        public function reset(Counter $c): bool {
                            return parent::reset($c);
                        }

                        public static function staticReset(Counter $c): bool {
                            return parent::staticReset($c);
                        }

                        public function viaNew(Counter $c): bool {
                            new parent($c);
                            return true;
                        }
                    }

                    function f(Counter $c, Child $r): void {
                        if ($c->n && $r->reset($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && Child::staticReset($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && $r->viaNew($c) && $c->n) {
                            echo "if";
                        }
                    }

                    function g(Counter $c): void {
                        if ($c->n) {
                            new Child($c);
                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
            ],
            'privatePropertyOfTheParentClassThatAnOverridingMethodWritesThroughTheParentMethod' => [
                'code' => '<?php
                    class Counter {
                        private int $n = 1;

                        public function reset(): bool {
                            $this->n = 0;
                            return true;
                        }

                        public static function f(SubCounter $c): int {
                            if ($c->n && $c->reset() && $c->n) {
                                echo "if";
                            }

                            $c->n = 1;
                            $c->reset();

                            return $c->n + 1;
                        }
                    }

                    final class SubCounter extends Counter {
                        public function reset(): bool {
                            return parent::reset();
                        }
                    }

                    trait Resets {
                        private int $n = 1;

                        public function reset(): bool {
                            $this->n = 0;
                            return true;
                        }
                    }

                    class TraitCounter {
                        use Resets;

                        public static function f(SubTraitCounter|InheritingTraitCounter $c): int {
                            if ($c->n && $c->reset() && $c->n) {
                                echo "if";
                            }

                            $c->n = 1;
                            $c->reset();

                            return $c->n + 1;
                        }
                    }

                    final class SubTraitCounter extends TraitCounter {
                        public function reset(): bool {
                            return parent::reset();
                        }
                    }

                    final class InheritingTraitCounter extends TraitCounter {
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'propertyOfANamedArgumentAfterAnUnpackedOneThatAFunctionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetC(int $a, Counter $c): bool {
                        $c->n = $a;
                        return true;
                    }

                    function outer(Counter $c): bool {
                        return resetC(...[0], c: $c);
                    }

                    function f(Counter $c): void {
                        if ($c->n && resetC(...[0], c: $c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && outer($c) && $c->n) {
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyOfAnArgumentThatAMethodPassesToItsOwnHelper' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    final class Resetter {
                        public function __construct(Counter $c) {
                            $c->n = 0;
                        }
                    }

                    final class Other {
                        public function go(Counter $c): bool {
                            $this->help($c);
                            return true;
                        }

                        public static function goStatic(Counter $c): bool {
                            self::helpStatic($c);
                            return true;
                        }

                        public function build(Counter $c): bool {
                            new Resetter($c);
                            return true;
                        }

                        private function help(Counter $c): void {
                            $c->n = 0;
                        }

                        private static function helpStatic(Counter $c): void {
                            $c->n = 0;
                        }
                    }

                    function f(Counter $c, Other $o): void {
                        if ($c->n && $o->go($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && Other::goStatic($c) && $c->n) {
                            echo "if";
                        }

                        if ($c->n && $o->build($c) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'propertyOfAnArgumentThatFunctionsCallingEachOtherWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetC(Counter $c): bool {
                        $c->n = 0;
                        return true;
                    }

                    function ping(Counter $c, int $i): bool {
                        return $i > 0 ? pong($c, $i - 1) : resetC($c);
                    }

                    function pong(Counter $c, int $i): bool {
                        return ping($c, $i);
                    }

                    function f(Counter $c): void {
                        if ($c->n && ping($c, 2) && $c->n) {
                            echo "if";
                        }
                    }',
            ],
            'itemsOfAPropertyOfAnArgumentThatAFunctionWrites' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int> */
                        public array $items = [];
                    }

                    function addItem(C $c): bool {
                        $c->items[] = 1;
                        return true;
                    }

                    function f(C $c): void {
                        if ($c->items === [] && addItem($c) && $c->items === []) {
                            echo "if";
                        }
                    }',
            ],
            'assigningThePropertyOfAnotherObjectForgetsWhatTheClausesSayOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public string $p = "";

                        public function f(C $other): void {
                            if ($this->p === "a") {
                                return;
                            }

                            $other->p = "a"; // $other may be $this

                            if ($this->p === "a") {
                                echo 1;
                            }
                        }
                    }',
            ],
            'assigningThePropertyOfAnotherObjectByItsNameForgetsWhatIsKnownOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public string $p = "";
                        public ?string $q = null;
                        /** @var array<string, int> */
                        public array $items = [];

                        public function clause(C $other): void {
                            if ($this->p === "a") {
                                return;
                            }

                            $other->{"p"} = "a"; // $other may be $this

                            if ($this->p === "a") {
                                echo 1;
                            }
                        }

                        public function type(C $other): void {
                            if ($this->q !== null) {
                                $name = "q";
                                $other->$name = null;

                                if ($this->q === null) {
                                    echo 1;
                                }
                            }
                        }

                        public function item(C $other): void {
                            $this->items["k"] = 1;
                            $other->{"items"}["k"] = 2;

                            if ($this->items["k"] === 2) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'concatenatingToThePropertyOfAnotherObjectForgetsWhatTheClausesSayOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public string $p = "";

                        public function g(C $other): void {
                            if ($this->p === "ab") {
                                return;
                            }

                            $other->p .= "b";

                            if ($this->p === "ab") {
                                echo 1;
                            }
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatAClosurePassedToACallbackFunctionWrites' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        preg_replace_callback("#x#", static function (array $m) use ($o): string {
                            $o->vars[] = "x";
                            return "";
                        }, "x");
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatACalledClosureWrites' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = static function () use ($o): void {
                            $o->vars = ["x"];
                        };
                        $write();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedCastObjectThatAClosureItHoldsWritesWhenPassedToACallbackFunction' => [
                'code' => '<?php
                    function f(string $s): void {
                        $state = (object) ["vars" => []];
                        $state->getVars = static function (array $m) use ($state): string {
                            $state->vars[] = $m[0];
                            return "";
                        };
                        $state->vars = [];
                        preg_replace_callback("#x#", $state->getVars, $s);
                        if ($state->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedCastObjectThatAClosureItHoldsWritesWhenPassedToACallbackFunctionInALoop' => [
                'code' => '<?php
                    /** @param list<string> $items */
                    function f(array $items): void {
                        $state = (object) ["vars" => []];
                        $state->getVars = static function (array $m) use ($state): string {
                            $state->vars[] = $m[0];
                            return "";
                        };
                        foreach ($items as $item) {
                            $state->vars = [];
                            preg_replace_callback("#x#", $state->getVars, $item);
                            if ($state->vars) {
                                echo "written";
                            }
                        }
                    }',
            ],
            'assigningANestedPropertyOfAnotherObjectForgetsWhatTheClausesSayOfItsAlias' => [
                'code' => '<?php
                    final class Leaf {
                        public string $p = "";
                    }

                    final class Holder {
                        public Leaf $c;

                        public function __construct() {
                            $this->c = new Leaf();
                        }
                    }

                    final class C {
                        public Holder $h;

                        public function __construct() {
                            $this->h = new Holder();
                        }

                        public function f(Leaf $other): void {
                            if ($this->h->c->p === "a") {
                                return;
                            }

                            $other->p = "a"; // $other may be $this->h->c

                            if ($this->h->c->p === "a") {
                                echo 1;
                            }
                        }
                    }',
            ],
            'assigningThePropertyOfAnUnrelatedObjectKeepsWhatTheClausesSayOfAnotherOne' => [
                'code' => '<?php
                    final class A {
                        public ?string $p = null;
                    }

                    final class B {
                        public ?string $p = null;
                    }

                    function f(A $a, B $b, bool $flag): void {
                        if ($a->p === null && !$flag) {
                            return;
                        }

                        $b->p = null; // a B is never an A

                        if (!$flag) {
                            echo strlen($a->p);
                        }
                    }',
            ],
            'propertyOfACastObjectHeldByAPropertyThatACallWrites' => [
                'code' => '<?php
                    /** @param object{a: stdClass} $o */
                    function w(object $o): void {
                        $o->a->b = 5;
                    }

                    function f(): void {
                        $o = (object) ["a" => (object) ["b" => 0]];
                        $o->a->b = 1;
                        w($o);
                        if ($o->a->b === 1) {
                            echo "unchanged";
                        }
                    }',
            ],
            'propertyOfACastObjectHeldByAPropertyThatACallInABranchWrites' => [
                'code' => '<?php
                    /** @param object{a: stdClass} $o */
                    function w(object $o): void {
                        $o->a->b = 5;
                    }

                    function f(bool $b): void {
                        $o = (object) ["a" => (object) ["b" => 0]];
                        $o->a->b = 1;
                        if ($b) {
                            w($o);
                        }
                        if ($o->a->b === 1) {
                            echo "unchanged";
                        }
                    }',
            ],
            'propertyOfACapturedCastObjectThatAClosureItHoldsWritesWhenCalled' => [
                'code' => '<?php
                    function f(): void {
                        $state = (object) ["vars" => []];
                        $state->write = static function () use ($state): void {
                            $state->vars = ["x"];
                        };
                        $state->vars = [];
                        ($state->write)();
                        if ($state->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatAClosurePassedToAMethodWrites' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    final class Runner {
                        /** @param callable(): void $callback */
                        public function run(callable $callback): void {
                            $callback();
                        }
                    }

                    function f(State $o, Runner $runner): void {
                        $o->vars = [];
                        $runner->run(static function () use ($o): void {
                            $o->vars[] = "x";
                        });
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatAnArrowFunctionWrites' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = fn(): array => $o->vars = ["x"];
                        $write();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatAClosurePassesToAWriter' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function add(State $state): void {
                        $state->vars[] = "x";
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = static function () use ($o): void {
                            add($o);
                        };
                        $write();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfACapturedObjectThatAClosureCallsAWritingMethodOn' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];

                        public function add(string $var): void {
                            $this->vars[] = $var;
                        }
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = static function () use ($o): void {
                            $o->add("x");
                        };
                        $write();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
            ],
            'propertyOfThisThatACallableArrayPassedToACallWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            array_map([$this, "add"], $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAFirstClassCallablePassedToACallWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            array_map($this->add(...), $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAnArrowFunctionPassedToACallWritesThroughAMethod' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            array_map(fn(int $i): int => $this->add($i), $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAClosurePassedToACallWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            array_map(function (int $i): int {
                                $this->negative = true;
                                return $i;
                            }, $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatACallableArrayInAVariableWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            $add = [$this, "add"];
                            array_map($add, $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAFirstClassCallableInAVariableWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            $add = $this->add(...);
                            array_map($add, $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatACalledCallableArrayWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            [$this, "add"](-1);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatCallUserFuncWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $negative = false;

                        private function add(int $i): int {
                            if ($i < 0) {
                                $this->negative = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            call_user_func([$this, "add"], -1);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfAnObjectThatItsMethodPassedAsACallableWrites' => [
                'code' => '<?php
                    class Counter {
                        public bool $negative = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }
                    }
                    /** @param list<int> $list */
                    function f(Counter $array, Counter $first_class, array $list): void {
                        $array->negative = false;
                        $first_class->negative = false;
                        array_map([$array, "add"], $list);
                        array_map($first_class->add(...), $list);
                        if ($array->negative) {
                            echo "negative";
                        }
                        if ($first_class->negative) {
                            echo "negative";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAnInheritedMethodInAVariableWrites' => [
                'code' => '<?php
                    class Counter {
                        public bool $negative = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }
                    }
                    final class Child extends Counter {
                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            $add = $this->add(...);
                            array_map($add, $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisThatAFirstClassCallableOfSelfOrParentWrites' => [
                'code' => '<?php
                    class Counter {
                        public bool $negative = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }
                    }

                    final class Child extends Counter {
                        private bool $zero = false;

                        private function check(int $i): int {
                            $this->zero = $i === 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            $this->zero = false;
                            array_map(parent::add(...), $list);
                            array_map(self::check(...), $list);
                            if ($this->negative) {
                                echo "negative";
                            }
                            if ($this->zero) {
                                echo "zero";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenABuiltinOnlyReadsTheCallable' => [
                'code' => '<?php
                    final class Holder {
                        private ?string $value = null;

                        public function reset(): void {
                            $this->value = null;
                        }

                        public function run(): int {
                            $this->value = "a";
                            if (!is_callable([$this, "reset"]) || count([$this, "reset"]) !== 2) {
                                return 0;
                            }
                            return strlen($this->value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'propertyOfThisThatACallableGivenToTheOneCallUserFuncCallsWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $called = false;

                        public function mark(): void {
                            $this->called = true;
                        }

                        /** @param callable(): void $callback */
                        public static function apply(callable $callback): void {
                            $callback();
                        }

                        public function run(): void {
                            $this->called = false;
                            call_user_func([self::class, "apply"], [$this, "mark"]);
                            if ($this->called) {
                                echo "called";
                            }
                        }
                    }',
            ],
            'propertyOfThisThatAClosurePassesThisToAWriterOf' => [
                'code' => '<?php
                    final class State {
                        public bool $on = false;
                        /** @var list<int> */
                        public array $list = [];

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->list = [];
                            array_map(function (int $i): int {
                                turnOn($this);
                                array_push($this->list, $i);
                                return $i;
                            }, $list);
                            if ($this->on) {
                                echo "on";
                            }
                            if ($this->list) {
                                echo "list";
                            }
                        }
                    }

                    function turnOn(State $state): void {
                        $state->on = true;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAnArrowFunctionOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => $this->mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodAssigns' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(function (int $i): int {
                                $this->on = true;
                                return $i;
                            }, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallableArrayOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map([$this, "mark"], $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAFirstClassCallableOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map($this->mark(...), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureInAVariableOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $mark = fn(int $i): int => $this->mark($i);
                            array_map($mark, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallableArrayInAVariableOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $mark = [$this, "mark"];
                            array_map($mark, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureCalledByACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            (fn(int $i): int => $this->mark($i))($list[0] ?? 0);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallableArrayCalledByACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            [$this, "mark"]($list[0] ?? 0);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackOfAMethodTheCalledOneCallsWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function inner(array $list): void {
                            array_map(fn(int $i): int => $this->mark($i), $list);
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $this->inner($list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureNestedInTheOnePassedToACallWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param callable():void $callback */
                        private function call(callable $callback): void {
                            $callback();
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => $i, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->call(function () use ($list): void {
                                $this->call(function () use ($list): void {
                                    $this->mark($list[0] ?? 0);
                                });
                            });
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallableArrayInTheClosurePassedToACallWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param callable():void $callback */
                        private function call(callable $callback): void {
                            $callback();
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => $i, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->call(function () use ($list): void {
                                array_map([$this, "mark"], $list);
                            });
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodPassesThisToAWriterOf' => [
                'code' => '<?php
                    final class State {
                        public bool $on = false;

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(function (int $i): int {
                                turnOn($this);
                                return $i;
                            }, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }

                    function turnOn(State $state): void {
                        $state->on = true;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodPassesToAMethodOfThis' => [
                'code' => '<?php
                    final class State {
                        public bool $on = false;

                        private function turnOn(State $state): void {
                            $state->on = true;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(function (int $i): int {
                                $this->turnOn($this);
                                return $i;
                            }, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodWritesThroughAnAncestorMethod' => [
                'code' => '<?php
                    class Counter {
                        public bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }
                    }

                    final class Child extends Counter {
                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => Counter::mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodWritesThroughAMethodOfSelf' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => self::mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodWritesThroughAMethodOfStatic' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => static::mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureOfACalledMethodWritesThroughAMethodOfParent' => [
                'code' => '<?php
                    class Counter {
                        public bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }
                    }

                    final class Child extends Counter {
                        public function mark(int $i): int {
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => parent::mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosurePassedToACallWritesThroughAMethodOfParent' => [
                'code' => '<?php
                    class Counter {
                        public bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }
                    }

                    final class Child extends Counter {
                        public function mark(int $i): int {
                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            array_map(fn(int $i): int => parent::mark($i), $list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatAClosureCapturedByTheOneOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $mark = function (int $i): int {
                                $this->on = true;
                                return $i;
                            };
                            array_map(fn(int $i): int => $mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatOneOfTwoCallbacksOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $add = fn(int $i): int => $i + 1;
                            array_map($list === [1] ? $add : fn(int $i): int => $this->mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackAssignedInABranchOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            if ($list === [1]) {
                                $mark = fn(int $i): int => $this->mark($i);
                            } else {
                                $mark = fn(int $i): int => $i + 1;
                            }
                            array_map($mark, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackAssignsTwoCallsAwayWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(function (int $i): int {
                                $this->on = true;
                                return $i;
                            }, $list);
                        }

                        /** @param list<int> $list */
                        private function outer(array $list): void {
                            $this->helper($list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->outer($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'typedPropertyThatAClosurePassedByTheConstructorAssignsMayBeUnset' => [
                'code' => '<?php
                    /** @var list<callable():void> */
                    $callbacks = [];

                    /** @param callable():void $callback */
                    function later(callable $callback): void {
                        global $callbacks;
                        $callbacks[] = $callback;
                    }

                    /** @psalm-suppress PropertyNotSetInConstructor */
                    final class Lazy {
                        public int $value;

                        public function __construct() {
                            later(function (): void {
                                $this->value = 1;
                            });
                        }

                        public function init(): void {
                            $this->value = 1;
                        }
                    }

                    function read(Lazy $lazy): int {
                        return $lazy->value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'typedPropertyThatAClosurePassedByTheConstructorAssignsThroughAMethodMayBeUnset' => [
                'code' => '<?php
                    /** @var list<callable():void> */
                    $callbacks = [];

                    /** @param callable():void $callback */
                    function later(callable $callback): void {
                        global $callbacks;
                        $callbacks[] = $callback;
                    }

                    /** @psalm-suppress PropertyNotSetInConstructor */
                    final class Lazy {
                        public int $value;

                        public function __construct() {
                            later(function (): void {
                                $this->init();
                            });
                        }

                        public function init(): void {
                            $this->value = 1;
                        }
                    }

                    function read(Lazy $lazy): int {
                        return $lazy->value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'typedPropertyThatACallableArrayPassedByTheConstructorAssignsMayBeUnset' => [
                'code' => '<?php
                    /** @var list<callable():void> */
                    $callbacks = [];

                    /** @param callable():void $callback */
                    function later(callable $callback): void {
                        global $callbacks;
                        $callbacks[] = $callback;
                    }

                    /** @psalm-suppress PropertyNotSetInConstructor */
                    final class Lazy {
                        public int $value;

                        public function __construct() {
                            later([$this, "init"]);
                        }

                        public function init(): void {
                            $this->value = 1;
                        }
                    }

                    function read(Lazy $lazy): int {
                        return $lazy->value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'typedPropertyThatAClosurePassedByAMethodTheConstructorCallsAssignsMayBeUnset' => [
                'code' => '<?php
                    /** @var list<callable():void> */
                    $callbacks = [];

                    /** @param callable():void $callback */
                    function later(callable $callback): void {
                        global $callbacks;
                        $callbacks[] = $callback;
                    }

                    /** @psalm-suppress PropertyNotSetInConstructor */
                    final class Lazy {
                        public int $value;

                        public function __construct() {
                            $this->register();
                        }

                        public function init(): void {
                            $this->value = 1;
                        }

                        private function register(): void {
                            later(function (): void {
                                $this->value = 1;
                            });
                        }
                    }

                    function read(Lazy $lazy): int {
                        return $lazy->value ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackReassignedToWhatACallMakesOfItWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        /**
                         * @param callable():void $callback
                         * @return callable():void
                         */
                        private function call(callable $callback): callable {
                            $callback();
                            return $callback;
                        }

                        private function helper(): void {
                            $mark = function (): void {
                                $this->on = true;
                            };
                            $mark = $this->call($mark);
                            $mark();
                        }

                        public function run(): void {
                            $this->on = false;
                            $this->helper();
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyThatACopyOfAClosureOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        private function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $mark = fn(int $i): int => $this->mark($i);
                            $copy = $mark;
                            $mark = null;
                            array_map($copy, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackReassignedInATryOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        private function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $mark = [$this, "mark"];
                            try {
                                if (random_int(0, 1) === 1) {
                                    $mark = fn(int $i): int => $i + 1;
                                }
                            } catch (Exception) {
                                $mark = fn(int $i): int => $i;
                            }
                            array_map($mark, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertiesTheConstructorSetsStaySetWhenACallbackOfACalledMethodWritesThem' => [
                'code' => '<?php
                    final class Counter {
                        private int $sum;
                        private int $last;

                        /** @param list<int> $list */
                        public function __construct(array $list) {
                            $this->sum = 0;
                            $this->last = 0;
                            $this->addAll($list);
                            echo $this->last + $this->sum;
                        }

                        /** @param list<int> $list */
                        private function addAll(array $list): void {
                            array_map([$this, "add"], $list);
                            array_map(function (int $i): int {
                                $this->last = $i;
                                return $i;
                            }, $list);
                        }

                        private function add(int $i): int {
                            $this->sum += $i;
                            return $this->sum;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfAHeldObjectThatAClosureOfACalledMethodWrites' => [
                'code' => '<?php
                    final class State {
                        public bool $on = false;
                        public bool $ready = false;
                    }

                    final class Holder {
                        private State $state;

                        public function __construct() {
                            $this->state = new State();
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $this->state->ready = true;
                            array_map(function (int $i): int {
                                $this->state->on = true;
                                return $i;
                            }, $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->state->on = false;
                            $this->helper($list);
                            if ($this->state->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfAHeldObjectThatAMethodOfItCalledByACalledMethodWrites' => [
                'code' => '<?php
                    final class Machine {
                        public int $coins = 0;

                        public function finish(): void {
                            $this->coins = 0;
                        }
                    }

                    final class Shop {
                        public function __construct(private Machine $machine) {}

                        private function close(): void {
                            $this->machine->finish();
                        }

                        public function sell(): string {
                            $this->machine->coins = 2;
                            $this->close();

                            return $this->machine->coins === 0 ? "empty" : "not empty";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAHeldObjectThatAPrivateMethodOfItWritesThroughTwoCalledMethods' => [
                'code' => '<?php
                    final class Machine {
                        public int $coins = 0;

                        public function finish(): void {
                            $this->reallyFinish();
                        }

                        private function reallyFinish(): void {
                            $this->coins = 0;
                        }
                    }

                    final class Shop {
                        public function __construct(private Machine $machine) {}

                        private function close(): void {
                            $this->machine->finish();
                        }

                        private function closeAll(): void {
                            $this->close();
                        }

                        public function sell(): string {
                            $this->machine->coins = 2;
                            $this->closeAll();

                            return $this->machine->coins === 0 ? "empty" : "not empty";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfANullableHeldObjectThatANullsafeCallOfACalledMethodWrites' => [
                'code' => '<?php
                    final class Machine {
                        public int $coins = 0;

                        public function finish(): void {
                            $this->coins = 0;
                        }
                    }

                    final class Shop {
                        public function __construct(private ?Machine $machine) {}

                        private function close(): void {
                            $this->machine?->finish();
                        }

                        public function sell(): string {
                            if ($this->machine === null) {
                                return "";
                            }

                            $this->machine->coins = 2;
                            $this->close();

                            return $this->machine->coins === 0 ? "empty" : "not empty";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemOfAPropertyOfAHeldObjectThatAMethodOfItCalledByAMethodOfAnArgumentAppends' => [
                'code' => '<?php
                    final class Inner {
                        /** @var list<int> */
                        public array $items = [];

                        public function push(): void {
                            $this->items[] = 1;
                        }
                    }

                    final class Outer {
                        public function __construct(public Inner $inner) {}

                        public function pushIndirect(): void {
                            $this->inner->push();
                        }
                    }

                    function f(Outer $o): void {
                        if ($o->inner->items === []) {
                            $o->pushIndirect();

                            if ($o->inner->items === []) {
                                echo "still empty";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyDeepInALinkedListAHeldObjectWritesRecursivelyIsForgotten' => [
                'code' => '<?php
                    final class Node {
                        public int $value = 0;
                        public ?Node $next = null;

                        public function bump(): void {
                            $this->value++;
                            $this->next?->bump();
                        }
                    }

                    final class Chain {
                        public function __construct(public Node $head) {}

                        public function bumpAll(): void {
                            $this->head->bump();
                        }
                    }

                    function f(Chain $c): void {
                        $c->head->value = 5;
                        $c->bumpAll();
                        if ($c->head->value === 5) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAParameterThatACallbackOfTheCalledFunctionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public bool $closure = false;
                        public bool $callable = false;
                        public bool $first_class = false;

                        public function mark(int $i): int {
                            $this->callable = $i < 0;
                            return $i;
                        }

                        public function markFirstClass(int $i): int {
                            $this->first_class = $i < 0;
                            return $i;
                        }
                    }

                    /** @param list<int> $list */
                    function apply(Counter $counter, array $list): void {
                        array_map(function (int $i) use ($counter): int {
                            $counter->closure = true;
                            return $i;
                        }, $list);
                        array_map([$counter, "mark"], $list);
                        array_map($counter->markFirstClass(...), $list);
                    }

                    /** @param list<int> $list */
                    function run(Counter $counter, array $list): void {
                        $counter->closure = false;
                        $counter->callable = false;
                        $counter->first_class = false;
                        apply($counter, $list);
                        if ($counter->closure) {
                            echo "closure";
                        }
                        if ($counter->callable) {
                            echo "callable";
                        }
                        if ($counter->first_class) {
                            echo "first class";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackOfACalledTraitMethodWrites' => [
                'code' => '<?php
                    trait Marks {
                        private bool $on = false;

                        private function mark(int $i): int {
                            $this->on = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => $this->mark($i), $list);
                        }
                    }

                    final class Counter {
                        use Marks;

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertiesTheConstructorSetsStaySetWhenACallableWritesThem' => [
                'code' => '<?php
                    final class Counter {
                        private int $sum;
                        private int $last;

                        /** @param list<int> $list */
                        public function __construct(array $list) {
                            if ($list) {
                                $this->sum = 1;
                                $this->last = 1;
                            } else {
                                $this->sum = 0;
                                $this->last = 0;
                            }
                            array_map([$this, "add"], $list);
                            array_map(function (int $i): int {
                                $this->last = $i;
                                return $i;
                            }, $list);
                        }

                        public function add(int $i): int {
                            $this->sum += $i;
                            return $this->sum;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyFoundOnThisStaysFoundAfterAClosureIsPassedToACall' => [
                'code' => '<?php
                    final class C {
                        /** @param list<int> $list */
                        public function run(array $list): void {
                            if (property_exists($this, "dynamic")) {
                                array_map(fn(int $i): int => $i + 1, $list);
                                /** @psalm-suppress MixedArgument */
                                echo $this->dynamic;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'assigningThePropertyOfAnotherObjectAddsTheValueToTheTypeOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): void {
                        if ($c->p !== null) {
                            $other->p = null; // $other may be $c

                            if ($c->p === null) {
                                echo 1;
                            }
                        }
                    }
                    function sameObject(C $c): void {
                        $other = $c;
                        $c->p = "a";
                        $other->p = "b";

                        if ($c->p === "b") {
                            echo 1;
                        }
                    }',
            ],
            'coalesceAssigningThePropertyOfAnotherObjectAddsTheValueToTheTypeOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): void {
                        if ($c->p === null) {
                            $other->p ??= "a";

                            if ($c->p !== null) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'writingAnItemOfThePropertyOfAnotherObjectAddsItToTheTypeOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): void {
                        if ($c->items === []) {
                            $other->items[] = 1;

                            if ($c->items !== []) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'assigningThePropertyOfOtherObjectsInALoopWidensTheTypeOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    /** @param list<C> $others */
                    function f(C $c, array $others): void {
                        $c->n = 0;

                        foreach ($others as $other) {
                            $other->n = $c->n + 1;
                        }

                        if ($c->n === 50) {
                            echo 1;
                        }
                    }',
            ],
            'assigningThePropertyOfAnotherObjectKeepsTheTypeThatHoldsForTheValueToo' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        $other->p = "a";

                        return strlen($c->p);
                    }
                    function sameValue(C $c, C $other): int {
                        if ($c->next === null || $c->next->p === null) {
                            return 0;
                        }

                        $other->next = $c->next;

                        return strlen($c->next->p);
                    }',
            ],
            'assigningThePropertyOfAnObjectThatIsAnotherOneKeepsTheType' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    final class D {
                        public ?string $p = null;
                    }
                    final class Copied {
                        public ?string $p = null;

                        public function __construct(?Copied $from = null) {
                            if ($from !== null && $from->p !== null) {
                                $this->p = null;
                                echo strlen($from->p);
                            }
                        }
                    }
                    function otherClass(C $c, D $other): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        $other->p = null;

                        return strlen($c->p);
                    }
                    function created(C $c): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        $other = new C();
                        $other->p = null;

                        return strlen($c->p);
                    }
                    function cloned(C $c): int {
                        $other = clone $c;

                        if ($other->p === null) {
                            return 0;
                        }

                        $c->p = null;

                        return strlen($other->p);
                    }
                    function held(C $c): int {
                        if ($c->next === null) {
                            return 0;
                        }

                        $c->next->next = null;

                        return $c->next->n;
                    }',
            ],
            'assigningAPropertyToAValueItsAliasCannotHoldKeepsTheTypeOfTheAlias' => [
                'code' => '<?php
                    interface Strategy {
                        public function decide(): bool;
                    }
                    class Decision {
                        public string|Strategy $strategy = "";
                    }
                    class Manager {
                        public function __construct(private Strategy $strategy) {}

                        public function decide(Decision $decision): bool {
                            $decision->strategy = get_class($this->strategy);

                            return $this->strategy->decide();
                        }
                    }
                    final class Text extends stdClass {
                        public string $p = "";
                    }
                    function f(Text $text, stdClass $other): int {
                        $text->p = "a";
                        $other->p = null;

                        return strlen($text->p);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assigningThePropertyOfTwoObjectsInALoopKeepsWhatBothValuesAre' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    /** @param list<array{C, C}> $pairs */
                    function f(array $pairs): void {
                        foreach ($pairs as [$a, $b]) {
                            $a->p = "a";
                            $b->p = "b";
                            echo strlen($a->p);
                        }
                    }',
            ],
            'writingAnItemOfThePropertyOfAnotherObjectKeepsWhatHoldsForTheValueToo' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    function f(C $c, C $other): int {
                        if (!isset($c->map["a"], $c->map["b"])) {
                            return 0;
                        }

                        $other->map["a"] = "x";

                        return strlen($c->map["a"]) + strlen($c->map["b"]);
                    }',
            ],
            'assigningThePropertyOfACopyOfANewObjectForgetsWhatTheClausesSayOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    function load(C $c): void {
                        $c->p = rand(0, 1) ? "p" : null;
                        $c->q = rand(0, 1) ? "q" : null;
                    }
                    function f(): void {
                        $c = new C();
                        $other = $c;
                        load($c);

                        if ($c->p === null || $c->q === null) {
                            $other->p = "x";
                            $other->q = "y";

                            if ($c->p !== null && $c->q !== null) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'appendingToThePropertyOfAnotherObjectKeepsItsAliasAnArray' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        /** @var "a"|"b" */
                        public string $letter = "a";
                        /** @var ?list<int> */
                        public ?array $ints = null;
                        /** @var array<string, list<string>> */
                        public array $lists = [];
                        public ?C $next = null;

                        public function __construct() {
                            echo "new";
                        }
                    }
                    function f(C $c, C $other): void {
                        $c->ints = [1];
                        $other->ints[] = 2;

                        foreach ($c->ints as $int) {
                            echo $int;
                        }
                    }
                    function nested(C $c, C $other): void {
                        if (!isset($c->lists["k"])) {
                            return;
                        }

                        $other->lists["k"][] = "a";

                        foreach ($c->lists["k"] as $string) {
                            echo $string;
                        }
                    }',
            ],
            'assigningThePropertyOfTwoObjectsInALoopKeepsWhatItIsDeclaredToHold' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        /** @var "a"|"b" */
                        public string $letter = "a";
                        /** @var ?list<int> */
                        public ?array $ints = null;
                        /** @var array<string, list<string>> */
                        public array $lists = [];
                        public ?C $next = null;

                        public function __construct() {
                            echo "new";
                        }
                    }
                    /** @param "a"|"b" $letter */
                    function letter(string $letter): void {
                        echo $letter;
                    }
                    /** @param list<array{C, C}> $pairs */
                    function f(array $pairs): void {
                        foreach ($pairs as [$a, $b]) {
                            $a->letter = "a";
                            $b->letter = "b";
                            letter($a->letter);
                            $a->ints = [1];
                            $b->ints = [2];
                            echo count($a->ints);
                        }
                    }',
            ],
            'assigningThePropertyOfAnotherObjectTheFunctionCreatesKeepsTheType' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        /** @var "a"|"b" */
                        public string $letter = "a";
                        /** @var ?list<int> */
                        public ?array $ints = null;
                        /** @var array<string, list<string>> */
                        public array $lists = [];
                        public ?C $next = null;

                        public function __construct() {
                            echo "new";
                        }
                    }
                    function f(C $given): int {
                        $a = new C();
                        $b = new C();
                        $all = [$a, $b];
                        $a->p = "a";
                        $given->p = "g";
                        $b->p = null;

                        return strlen($a->p) + strlen($given->p) + count($all);
                    }',
            ],
            'assigningThePropertyOfACreatedObjectPassedByValueKeepsTheTypeOfOthers' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                    }
                    function show(C $c): void {
                        echo $c->p ?? "none";
                    }
                    function f(C $c): int {
                        $new = new C();
                        show($new);
                        $c->p = "a";
                        $new->p = null;

                        return strlen($c->p);
                    }',
            ],
            'assigningACapturedVariableANewObjectForgetsWhatTheClausesSayOfItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        /** @var array<string, array<string, ?string>> */
                        public array $items = [];
                    }
                    function f(C $c, bool $b): Closure {
                        return function (C $other) use ($c, $b): void {
                            if ($b) {
                                $c = new C();
                            }

                            if ($c->p === null || $c->q === null) {
                                $other->p = "x";
                                $other->q = "y";

                                if ($c->p !== null && $c->q !== null) {
                                    echo 1;
                                }
                            }
                        };
                    }',
            ],
            'assigningAPropertyKeepsTheClausesAfterOneOnAnItemOfIt' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int> */
                        public array $items = [];
                    }

                    function f(C $c, ?string $s, bool $b): string {
                        if (!(isset($c->items[0]) || $b)) {
                            return "";
                        }

                        if ($s === null && !$b) {
                            return "";
                        }

                        $c->items = [];

                        if (!$b) {
                            return $s;
                        }

                        return "";
                    }',
            ],
            'aMethodWritingAPropertyKeepsTheClausesAfterOneOnAnItemOfIt' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int> */
                        public array $items = [];

                        public function reset(): void {
                            $this->items = [];
                        }
                    }

                    function f(C $c, ?string $s, bool $b): string {
                        if (!(isset($c->items[0]) || $b)) {
                            return "";
                        }

                        if ($s === null && !$b) {
                            return "";
                        }

                        $c->reset();

                        if (!$b) {
                            return $s;
                        }

                        return "";
                    }',
            ],
            'identicalComparisonOfAShapeWithAListOfARangeOfItsValues' => [
                'code' => '<?php
                    /** @param list<int<1, max>> $ints */
                    function one(int $i, array $ints): bool {
                        return [$i] === $ints;
                    }

                    /** @param list<int<1, max>> $ints */
                    function two(int $i, array $ints): bool {
                        return [$i, $i] === $ints;
                    }

                    /** @param array{id: int, name?: string, ...<string, int>} $shape */
                    function keyed(int $i, array $shape): bool {
                        return ["id" => $i] === $shape;
                    }',
            ],
            'typeCheckOfAnUnpackedArgument' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value): void {
                        if (is_array(...[$value])) {}
                        if (is_string(...[$value])) {}
                    }',
            ],
            'arraysOfDisjointKeysCanBothBeEmpty' => [
                'code' => '<?php
                    /** @return array<string, string> */
                    function getMap(): array {
                        return [];
                    }

                    /**
                     * @param array<string, string> $map
                     * @param list<int> $list
                     */
                    function f(array $map, array $list): bool {
                        if (array_is_list(getMap())) {}
                        if (!array_is_list(getMap())) {}

                        return $map === $list;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectShapeCanBeAFinalClassWithAMagicGetterOrDynamicProperties' => [
                'code' => '<?php
                    final class Magic {
                        public function __get(string $name): mixed {
                            return $name;
                        }
                    }

                    #[AllowDynamicProperties]
                    final class Dynamic {}

                    /** @param object{foo: string} $s */
                    function f(Magic $m, Dynamic $d, object $s): void {
                        if ($m === $s) {
                            /** @psalm-check-type-exact $m = Magic&object{foo: string} */;
                        }

                        if ($s !== $d) {
                            echo "other";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'objectShapeCanBeAChildOfANonFinalClass' => [
                'code' => '<?php
                    class Base {}

                    /** @return object{foo: string} */
                    function shape(): object {
                        return new class extends Base {
                            public string $foo = "";
                        };
                    }

                    /** @param object{foo: string} $s */
                    function f(object $s, Base $b): bool {
                        if (shape() instanceof Base) {}

                        return $s === $b;
                    }',
            ],
            'isNullOfAVoidCall' => [
                'code' => '<?php
                    function v(): void {}

                    if (is_null(v())) {
                        echo "always";
                    }',
            ],
            'typeChecksOfReturnValuesThatMayHold' => [
                'code' => '<?php
                    interface I {}
                    class C {}

                    function cb(): callable {
                        return "strlen";
                    }

                    function it(): iterable {
                        return [];
                    }

                    function c(): C {
                        return new C();
                    }

                    function o(): object {
                        return new C();
                    }

                    function intOrString(): int|string {
                        return 1;
                    }

                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function id($t) {
                        return $t;
                    }

                    /** @param mixed $m */
                    function f($m): void {
                        if (is_string(cb())) {}
                        if (is_array(cb())) {}
                        if (is_object(cb())) {}
                        if (is_array(it())) {}
                        if (is_object(it())) {}
                        if (it() instanceof Traversable) {}
                        if (c() instanceof I) {}
                        if (o() instanceof I) {}
                        if (is_iterable(o())) {}
                        if (is_numeric(intOrString())) {}
                        if (is_string(id($m))) {}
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
            'itemKeyNotAssignedInATernaryBranchKeepsItsType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, non-empty-list<int>> */
                    function items(): array {
                        return ['b' => [1]];
                    }

                    function f(string $k, string $j, bool $b): void {
                        $a = items();
                        $a[$k] = [];
                        $x = $b ? ($j = 'a') : 'q';

                        if (($a[$k] ?? null) === [1]) {
                            echo $x;
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
            ],
            'countOfANonEmptyArrayIsStillRedundantWithoutAnObject' => [
                'code' => '<?php
                    /** @param non-empty-array<int, string> $errors */
                    function f(array $errors): string
                    {
                        return count($errors) > 0 ? "some" : "none";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'countBelowTheSizeOfAShapeIsStillRedundantWithoutAnObject' => [
                'code' => '<?php
                    /** @param list{string} $errors */
                    function f(array $errors): string
                    {
                        return count($errors) < 3 ? "few" : "many";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'emptyOnAKeyAnUnsealedShapeLists' => [
                'code' => '<?php
                    /** @param array{a: stdClass, ...<string, stdClass>} $a */
                    function unsealed(array $a): void {
                        if (empty($a["a"])) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'comparisonOfAClassConstantDocblockTypeAfterANullCheckIsADocblockContradiction' => [
                'code' => '<?php
                    final class C {
                        public const A = "a";
                        public const B = "b";

                        /** @param self::*|null $s */
                        public function f(?string $s): void {
                            if (null !== $s) {
                                if ($s === "c") {}
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'functionCallOnAClassConstantDocblockTypeAfterANullCheckIsRedundantGivenTheDocblock' => [
                'code' => '<?php
                    final class C {
                        public const A = "a";
                        public const B = "b";

                        /** @param self::A|self::B|null $s */
                        public function f(?string $s): void {
                            if (null !== $s) {
                                echo strtolower($s);
                            }
                        }
                    }',
                'error_message' => 'RedundantFunctionCallGivenDocblockType',
            ],
            'comparisonOfAGlobalConstantDocblockTypeAfterANullCheckIsADocblockContradiction' => [
                'code' => '<?php
                    const G_A = "a";
                    const G_B = "b";

                    /** @param G_*|null $s */
                    function f(?string $s): void {
                        if (null !== $s) {
                            if ($s === "c") {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'comparisonOfAnIntMaskOfClassConstantsDocblockTypeAfterANullCheckIsADocblockContradiction' => [
                'code' => '<?php
                    final class C {
                        public const FLAG_A = 1;
                        public const FLAG_B = 2;

                        /** @param int-mask-of<self::FLAG_*>|null $f */
                        public function f(?int $f): void {
                            if (null !== $f) {
                                if ($f === 8) {}
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => ['IntMaskComparison'],
            ],
            'comparisonOfAValueOfAClassConstantDocblockTypeAfterANullCheckIsADocblockContradiction' => [
                'code' => '<?php
                    final class C {
                        public const MAP = ["x" => "a"];

                        /** @param value-of<self::MAP>|null $s */
                        public function f(?string $s): void {
                            if (null !== $s) {
                                if ($s === "c") {}
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'assigningThePropertyOfAnotherObjectKeepsWhatHoldsForTheOldAndTheNewValue' => [
                'code' => '<?php
                    final class C {
                        public string $p = "";

                        public function f(C $other): void {
                            if ($this->p === "a") {
                                return;
                            }

                            $other->p = "b";

                            if ($this->p === "a") {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'assigningNullToThePropertyOfAnotherObjectMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other, bool $b): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        $other->p = null;

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfAnotherObjectInABranchMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other, bool $b): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        if ($b) {
                            $other->p = null;
                        }

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'destructuringNullIntoThePropertyOfAnotherObjectMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other, bool $b): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        [$other->p] = [null];

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningMixedToThePropertyOfAnotherObjectGivesTheDeclaredTypeToItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    /** @param mixed $v */
                    function f(C $c, C $other, $v): int {
                        if ($c->p === null) {
                            return 0;
                        }

                        $other->p = $v;

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['MixedAssignment'],
            ],
            'assigningThePropertyOfAnotherObjectInALoopMayMakeItsAliasNullInTheNextIteration' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    /** @param list<C> $others */
                    function f(C $c, array $others): void {
                        if ($c->p === null) {
                            return;
                        }

                        foreach ($others as $other) {
                            echo strlen($c->p);
                            $other->p = null;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningAnObjectToThePropertyOfAnotherObjectForgetsWhatItsAliasHolds' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public int $n = 0;
                        public ?C $next = null;
                        /** @var list<int> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): int {
                        if ($c->next === null || $c->next->p === null) {
                            return 0;
                        }

                        $other->next = new C();

                        return strlen($c->next->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfACopyOfANewObjectMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    function f(): int {
                        $c = new C();
                        $other = $c;
                        $c->p = "a";
                        $other->p = null;

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfACopyOfThisInAConstructorMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class D {
                        public ?string $p = null;

                        public function __construct() {
                            $self = $this;
                            $this->p = "a";
                            $self->p = null;
                            echo strlen($this->p);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'writingNullToAnItemOfThePropertyOfAnotherObjectMayMakeTheItemOfItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    function f(C $c, C $other): int {
                        if (!isset($c->map["a"])) {
                            return 0;
                        }

                        $other->map["a"] = null;

                        return strlen($c->map["a"]);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningThePropertyOfAnotherObjectKeepsTheReferencesToItsAlias' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        public ?C $next = null;
                        /** @var array<string, ?string> */
                        public array $map = [];
                    }
                    /** @param mixed $v */
                    function f(C $c, C $other, $v): int {
                        $ref = &$c->p;
                        $c->p = "a";
                        $other->p = $v;
                        $c->p = "x";
                        $ref = null;

                        return strlen($c->p);
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => ['MixedAssignment'],
            ],
            'assigningNullToThePropertyOfAnObjectThatMayBeTheCreatedOneMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        /** @var "a"|"b" */
                        public string $letter = "a";
                        /** @var ?list<int> */
                        public ?array $ints = null;
                        /** @var array<string, list<string>> */
                        public array $lists = [];
                        public ?C $next = null;

                        public function __construct() {
                            echo "new";
                        }
                    }
                    function f(C $c): int {
                        $c->next = new C();
                        $c->next->p = "a";
                        $next = $c->next;
                        $next->p = null;

                        return strlen($c->next->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfAReassignedParameterMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        /** @var "a"|"b" */
                        public string $letter = "a";
                        /** @var ?list<int> */
                        public ?array $ints = null;
                        /** @var array<string, list<string>> */
                        public array $lists = [];
                        public ?C $next = null;

                        public function __construct() {
                            echo "new";
                        }
                    }
                    function f(C $c, C $other): int {
                        $new = new C();
                        $new->p = "a";
                        $other = $new;
                        $other->p = null;

                        return strlen($new->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfAnObjectPassedByReferenceMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                    }
                    function replace(C &$c, C $other): void {
                        $c = $other;
                    }
                    function f(C $c): int {
                        $new = new C();
                        $c->p = "a";
                        replace($new, $c);
                        $new->p = null;

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfAnObjectHeldByReferenceMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                    }
                    function f(C $c): int {
                        $new = new C();
                        $holder = [&$new];
                        $holder[0] = $c;
                        $c->p = "a";
                        $new->p = null;

                        return strlen($c->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['MixedPropertyAssignment'],
            ],
            'writingNullToANestedItemOfThePropertyOfAnotherObjectMayMakeTheItemOfItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        /** @var array<string, array<string, ?string>> */
                        public array $items = [];
                    }
                    function f(C $c, C $other): int {
                        if (!isset($c->items["a"]["b"])) {
                            return 0;
                        }

                        $other->items["a"]["b"] = null;

                        return strlen($c->items["a"]["b"]);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assigningNullToThePropertyOfAByReferenceParameterMayMakeItsAliasNull' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;
                        public ?string $q = null;
                        /** @var array<string, array<string, ?string>> */
                        public array $items = [];
                    }
                    function f(C &$c, callable $replace): int {
                        $new = new C();
                        $new->p = "a";
                        $replace($new); // may assign it to $c
                        $c->p = null;

                        return strlen($new->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'notIdenticalToTrueOfATemplateBoundedByInt' => [
                'code' => '<?php
                    /**
                     * @template U of int
                     * @param U $u
                     */
                    function notTrue($u): int {
                        if ($u !== true) {
                            return 1;
                        }

                        return 2;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'ternaryReportsTheNegationOfItsOwnCondition' => [
                'code' => '<?php
                    function f(int $i): int {
                        return $i !== 1 ? 1 : ($i === 1 ? 2 : 3);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:63 - Type 1 for $i is always 1, so its negation can never be true',
                'error_levels' => ['RedundantCondition'],
            ],
            'redundantNegatedAssertionOnATemplateIsReportedAsRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $x
                     */
                    function f($x): void {
                        if (!is_bool($x)) {
                            echo $x;
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:30 - Docblock-defined type T:fn-f as int for $x is never bool',
            ],
            'negatedIsResourceOnTemplateOfStringIsRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $x
                     */
                    function f($x): void {
                        if (!is_resource($x)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:30 - Docblock-defined type T:fn-f as string for $x is never resource',
            ],
            'secondFalsyTwiceWithOffsetAdded' => [
                'code' => '<?php
                    /**
                     * @param array{a?:int,b?:string} $p
                     */
                    function f(array $p) : void {
                        if (!$p) {
                            throw new RuntimeException("");
                        }
                        if (rand(0, 1)) {
                            $p["a"] = 3;
                        }
                        assert(!!$p);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'propertyOfACapturedObjectThatAClosureOnlyReadsStaysNarrowed' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $read = static function () use ($o): int {
                            return count($o->vars);
                        };
                        $read();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'propertyOfAnObjectShadowedByAnArrowFunctionParameterStaysNarrowed' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = fn(State $o): array => $o->vars = ["x"];
                        $write(new State());
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'propertyOfAnObjectThatAClosureDoesNotCaptureStaysNarrowed' => [
                'code' => '<?php
                    final class State {
                        /** @var list<string> */
                        public array $vars = [];
                    }

                    function f(State $o): void {
                        $o->vars = [];
                        $write = static function (): void {
                            $o = new State();
                            $o->vars = ["x"];
                        };
                        $write();
                        if ($o->vars) {
                            echo "written";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'propertyThatAMethodPassedAsACallableDoesNotWriteStaysNarrowed' => [
                'code' => '<?php
                    final class Counter {
                        public bool $negative = false;
                        public bool $done = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->done = false;
                            array_map([$this, "add"], $list);
                            array_map($this->add(...), $list);
                            array_map(fn(int $i): int => $this->add($i), $list);
                            if ($this->done) {
                                echo "written";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisStaysNarrowedWhenTheMethodOfAnotherObjectIsPassed' => [
                'code' => '<?php
                    final class Counter {
                        public bool $negative = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(Counter $other, array $list): void {
                            $this->negative = false;
                            array_map([$other, "add"], $list);
                            array_map($other->add(...), $list);
                            if ($this->negative) {
                                echo "written";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyOfThisStaysNarrowedWhenAStaticClosureIsPassed' => [
                'code' => '<?php
                    final class Counter {
                        public bool $negative = false;

                        public function add(int $i): int {
                            $this->negative = $i < 0;
                            return $i;
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->negative = false;
                            array_map(static fn(int $i): int => $i + 1, $list);
                            if ($this->negative) {
                                echo "written";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'propertyThatACallbackOfACalledMethodDoesNotWriteStaysNarrowed' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        private int $count = 0;

                        private function other(int $i): int {
                            $this->count++;
                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            array_map(fn(int $i): int => $this->other($i), $list);
                            array_map([$this, "other"], $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall', 'UnusedMethodCall', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenACalledMethodOnlyReturnsTheClosureWritingIt' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @return Closure(int):int */
                        private function getMarker(): Closure {
                            return fn(int $i): int => $this->mark($i);
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $this->getMarker();
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall', 'UnusedMethodCall', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenACalledMethodPassesTheMethodOfAnotherObject' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            $other = new Counter();
                            array_map([$other, "mark"], $list);
                            array_map(fn(int $i): int => $other->mark($i), $list);
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall', 'UnusedMethodCall', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenACalledMethodPassesAnArrayWithKeys' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(): void {
                            $this->on = true;
                        }

                        /** @param array<string, mixed>|callable():void|int $value */
                        private function take(array|callable|int $value): void {
                            echo is_int($value) ? "int" : "other";
                        }

                        private function helper(): void {
                            $this->take(["object" => $this, "method" => "mark"]);
                        }

                        public function run(): void {
                            $this->on = false;
                            $this->helper();
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenACalledMethodPassesAVariableThatHeldACallable' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(): void {
                            $this->on = true;
                        }

                        /** @param array<string, mixed>|callable():void|int $value */
                        private function take(array|callable|int $value): void {
                            echo is_int($value) ? "int" : "other";
                        }

                        private function helper(): void {
                            $callback = [$this, "mark"];
                            $callback = 0;
                            $this->take($callback);
                        }

                        public function run(): void {
                            $this->on = false;
                            $this->helper();
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyStaysNarrowedWhenACalledMethodOnlyChecksTheCallable' => [
                'code' => '<?php
                    final class Counter {
                        private bool $on = false;

                        public function mark(int $i): int {
                            if ($i < 0) {
                                $this->on = true;
                            }

                            return $i;
                        }

                        /** @param list<int> $list */
                        private function helper(array $list): void {
                            if (is_callable([$this, "mark"]) && count([$this, "mark"]) === 2) {
                                echo count($list);
                            }
                        }

                        /** @param list<int> $list */
                        public function run(array $list): void {
                            $this->on = false;
                            $this->helper($list);
                            if ($this->on) {
                                echo "on";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall', 'UnusedMethodCall', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'propertyOfAParameterStaysNarrowedWhenAClosureWritesItsOwnParameter' => [
                'code' => '<?php
                    final class Counter {
                        public bool $on = false;
                    }

                    /** @param list<Counter> $list */
                    function apply(Counter $counter, array $list): void {
                        array_map(static function (Counter $counter): void {
                            $counter->on = true;
                        }, $list);
                    }

                    /** @param list<Counter> $list */
                    function run(Counter $counter, array $list): void {
                        $counter->on = false;
                        apply($counter, $list);
                        if ($counter->on) {
                            echo "on";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['UnusedFunctionCall', 'UnusedMethodCall', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'redundantCoalesceOnCallNamesTheLeftOperand' => [
                'code' => '<?php
                    function getArray(): array {
                        return [];
                    }

                    echo count(getArray() ?? []);',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Type array<array-key, mixed> for getArray() is never null',
            ],
            'redundantCoalesceOnMethodCallNamesTheCode' => [
                'code' => '<?php
                    final class A {
                        public function m(): int {
                            return 1;
                        }
                    }

                    function f(A $a): int {
                        return $a->m() ?? ($a->m() ?? 1);
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Type int for $a->m() is never null',
            ],
            'issetAfterANotNullCheckOfAConditionallyDefinedVariableIsRedundant' => [
                'code' => '<?php
                    final class Item {
                        public function name(): string {
                            return "i";
                        }
                    }

                    function pick(bool $first): string {
                        if ($first) {
                            $item = new Item();
                        }

                        if ($item !== null && isset($item)) {
                            return $item->name();
                        }

                        return "";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29',
                'error_levels' => ['PossiblyUndefinedVariable'],
                'php_version' => '8.1',
            ],
            'notNullAfterAnIssetOfAConditionallyDefinedVariableIsRedundant' => [
                'code' => '<?php
                    final class Item {
                        public function name(): string {
                            return "i";
                        }
                    }

                    function pick(bool $first): string {
                        if ($first) {
                            $item = new Item();
                        }

                        if (isset($item) && $item !== null) {
                            return $item->name();
                        }

                        return "";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:45',
                'error_levels' => ['MixedReturnStatement', 'MixedMethodCall'],
                'php_version' => '8.1',
            ],
            'inequalityWithAnEmptyArrayOfANonEmptyArrayIsRedundant' => [
                'code' => '<?php
                    $a = [1, 2];
                    array_shift($a);

                    if ($a !== []) {
                        echo 1;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - list{2} can never be an empty array',
            ],
            'inequalityWithAnEmptyArrayOfADocblockNonEmptyArrayIsRedundant' => [
                'code' => '<?php
                    /** @var non-empty-list<int> $a */
                    $a = [];

                    if ($a !== []) {
                        echo 1;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - Docblock-defined type non-empty-list<int> can never be an empty array',
            ],
            'negatedTypeCheckOfAKnownTypeExplainsThatItCanNeverBeTrue' => [
                'code' => '<?php
                    $a = "some";

                    if (!is_string($a)) {
                        throw new Exception();
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - '
                    . 'Type \'some\' for $a is always string, so its negation can never be true',
            ],
            'isCallableOnDeclaredCallableArray' => [
                'code' => '<?php
                    /** @param callable-array{0: string, 1: non-empty-string} $c */
                    function f(array $c): void {
                        if (is_callable($c)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'instanceofOfATemplateParamAlreadyNarrowedToTheClass' => [
                'code' => '<?php
                    interface Node {}
                    final class Branch implements Node {}

                    /**
                     * @template T as Node
                     * @param T $node
                     */
                    function visit(Node $node): void {
                        if ($node instanceof Branch) {
                            if ($node instanceof Branch) {
                                echo "branch";
                            }
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'instanceofOfATemplateParamBoundedByUnionAlreadyNarrowedToTheInterface' => [
                'code' => '<?php
                    interface Node {}
                    class Leaf {}
                    final class Branch implements Node {}

                    /**
                     * @template T as Leaf|Branch
                     * @param T $node
                     */
                    function visit($node): void {
                        if ($node instanceof Node) {
                            if ($node instanceof Node) {
                                echo "node";
                            }
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'ifFalse' => [
                'code' => '<?php
                    $y = false;
                    if ($y) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'ifNotTrue' => [
                'code' => '<?php
                    $y = true;
                    if (!$y) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'ifTrue' => [
                'code' => '<?php
                    $y = true;
                    if ($y) {}',
                'error_message' => 'RedundantCondition',
            ],
            'unnecessaryInstanceof' => [
                'code' => '<?php
                    class One {
                        public function fooFoo() : void {}
                    }

                    $var = new One();

                    if ($var instanceof One) {
                        $var->fooFoo();
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'failedTypeResolution' => [
                'code' => '<?php
                    class A { }

                    /**
                     * @return void
                     */
                    function fooFoo(A $a) {
                        if ($a instanceof A) {
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'failedTypeResolutionWithDocblock' => [
                'code' => '<?php
                    class A { }

                    /**
                     * @param  A $a
                     * @return void
                     */
                    function fooFoo(A $a) {
                        if ($a instanceof A) {
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'typeResolutionFromDocblockAndInstanceof' => [
                'code' => '<?php
                    class A { }

                    /**
                     * @param  A $a
                     * @return void
                     * @psalm-suppress RedundantConditionGivenDocblockType
                     */
                    function fooFoo($a) {
                        if ($a instanceof A) {
                            if ($a instanceof A) {
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'docblockInstanceofOrNegatedAssignmentIsRedundant' => [
                'code' => '<?php
                    interface Tag {}
                    final class InvalidTag implements Tag {}
                    final class VarTag implements Tag {
                        public function getType(): ?object {
                            return null;
                        }
                    }

                    function f(Tag $t): ?object {
                        /** @var VarTag $t */
                        if ($t instanceof InvalidTag || !$type = $t->getType()) {
                            return null;
                        }
                        return $type;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'typeResolutionRepeatingConditionWithSingleVar' => [
                'code' => '<?php
                    $a = rand(0, 10) > 5;
                    if ($a && $a) {}',
                'error_message' => 'RedundantCondition',
            ],
            'typeResolutionRepeatingConditionWithVarInMiddle' => [
                'code' => '<?php
                    $a = rand(0, 10) > 5;
                    $b = rand(0, 10) > 5;
                    if ($a && $b && $a) {}',
                'error_message' => 'RedundantCondition',
            ],
            'typeResolutionRepeatingOredConditionWithSingleVar' => [
                'code' => '<?php
                    $a = rand(0, 10) > 5;
                    if ($a || $a) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'typeResolutionRepeatingOredConditionWithVarInMiddle' => [
                'code' => '<?php
                    $a = rand(0, 10) > 5;
                    $b = rand(0, 10) > 5;
                    if ($a || $b || $a) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'typeResolutionIsIntAndIsNumeric' => [
                'code' => '<?php
                    $c = rand(0, 10) > 5 ? "hello" : 3;
                    if (is_int($c) && is_numeric($c)) {}',
                'error_message' => 'RedundantCondition',
            ],
            'typeResolutionWithInstanceOfAndNotEmpty' => [
                'code' => '<?php
                    $x = rand(0, 10) > 5 ? new stdClass : null;
                    if ($x instanceof stdClass && $x) {}',
                'error_message' => 'RedundantCondition',
            ],
            'methodWithMeaninglessCheck' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one) {
                            if (!$one) {
                                // do nothing
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'twoVarLogicNotNestedWithElseifNegatedInIf' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): ?string {
                        if ($a) {
                            $a = null;
                        } elseif ($b) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'refineTypeInMethodCall' => [
                'code' => '<?php
                    class A {}

                    /** @return ?A */
                    function getA() {
                      return rand(0, 1) ? new A : null;
                    }

                    function takesA(A $a): void {}

                    $a = getA();
                    if ($a instanceof A) {}
                    /** @psalm-suppress PossiblyNullArgument */
                    takesA($a);
                    if ($a instanceof A) {}',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:15',
            ],
            'replaceFalseType' => [
                'code' => '<?php
                    function foo(bool $b) : void {
                      if (!$b) {
                        $b = true;
                      }

                      if ($b) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'replaceTrueType' => [
                'code' => '<?php
                    function foo(bool $b) : void {
                      if ($b) {
                        $b = false;
                      }

                      if ($b) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'disallowFloatCheckAfterSettingToVar' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        if (rand(0, 1)) {
                            $x = 125;
                        }

                        if (is_float($x)) {
                            echo "Is a float.";
                        } else {
                            echo "Is an int.";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'disallowTwoIntValueChecksDueToConditionalOverflow' => [
                'code' => '<?php
                    function foo(int $x) : void {
                        $x = $x + 1;

                        if (is_int($x)) {
                        } elseif (is_int($x)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6',
            ],
            'paradoxicalElseIfRepeatingAValueOfALongChain' => [
                'code' => '<?php
                    function foo(string $s) : int {
                        if ($s === "a") {
                            return 1;
                        } elseif ($s === "b") {
                            return 2;
                        } elseif ($s === "c") {
                            return 3;
                        } elseif ($s === "d") {
                            return 4;
                        } elseif ($s === "b") {
                            return 5;
                        }
                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
            ],
            'redundantLastElseIfOfALongChain' => [
                'code' => '<?php
                    function foo(int $i) : int {
                        $s = ["a", "b", "c", "d", "e"][abs($i) % 5];
                        if ($s === "a") {
                            return 1;
                        } elseif ($s === "b") {
                            return 2;
                        } elseif ($s === "c") {
                            return 3;
                        } elseif ($s === "d") {
                            return 4;
                        } elseif ($s === "e") {
                            return 5;
                        }
                        return 0;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:12',
            ],
            'impossibleElseIfAfterAllValuesOfALongChain' => [
                'code' => '<?php
                    function foo(int $i) : int {
                        $s = ["a", "b", "c", "d"][abs($i) % 4];
                        if ($s === "a") {
                            return 1;
                        } elseif ($s === "b") {
                            return 2;
                        } elseif ($s === "c") {
                            return 3;
                        } elseif ($s === "e") {
                            return 5;
                        }
                        return 0;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10',
            ],
            'redundantEmptyArray' => [
                'code' => '<?php
                    $x = ["key" => "value"];
                    if ($x) {
                        var_export($x);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantConditionStringNotFalse' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if ($s !== false ) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantConditionStringNotTrue' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if ($s !== true ) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantConditionAfterRemovingFalse' => [
                'code' => '<?php
                    $s = rand(0, 1) ? rand(0, 5) : false;

                    if ($s !== false) {
                        if (is_int($s)) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantConditionAfterRemovingTrue' => [
                'code' => '<?php
                    $s = rand(0, 1) ? rand(0, 5) : true;

                    if ($s !== true) {
                        if (is_int($s)) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'impossibleNullEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i !== null;',
                'error_message' => 'RedundantCondition',
            ],
            'impossibleTrueEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i !== true;',
                'error_message' => 'RedundantCondition',
            ],
            'impossibleFalseEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i !== false;',
                'error_message' => 'RedundantCondition',
            ],
            'impossibleNumberEquality' => [
                'code' => '<?php
                    $i = 5;
                    echo $i !== 3;',
                'error_message' => 'RedundantCondition',
            ],
            'alwaysTrueBinaryOp' => [
                'code' => '<?php
                    function foo ($a) : void {
                        if (!$a) return;
                        $b = $a && rand(0, 1);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'negatedIsSubclassOfASubclassIsImpossible' => [
                'code' => '<?php
                    class A {}
                    final class B extends A {}
                    function f(B $x): void {
                        if (!is_subclass_of($x, A::class)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Type B for $x'
                    . ' is always subclass-string-A, so its negation can never be true',
            ],
            'isSubclassOfASubclassIsRedundant' => [
                'code' => '<?php
                    class A {}
                    final class B extends A {}
                    function f(B $x): void {
                        if (is_subclass_of($x, A::class)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Type B for $x'
                    . ' is always subclass-string-A',
            ],
            'negatedIsSubclassOfAnAbstractClassIsImpossible' => [
                'code' => '<?php
                    abstract class A {}
                    function f(A $x): void {
                        if (!is_subclass_of($x, A::class)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30',
            ],
            'isSubclassOfAnInterfaceByAnObjectOfItIsRedundant' => [
                'code' => '<?php
                    interface I {}
                    function f(I $x): void {
                        if (is_subclass_of($x, I::class)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'negatedInstanceof' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    function foo(A $a) : void {
                        if (!$a instanceof B) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantInstanceof' => [
                'code' => '<?php
                    /** @param Exception $a */
                    function foo($a) : void {
                        if ($a instanceof \Exception) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'preventDocblockTypesBeingIdenticalToTrue' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if ($a === true) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventDocblockTypesBeingIdenticalToTrueReversed' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if (true === $a) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventDocblockTypesBeingIdenticalToFalse' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if ($a === false) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventDocblockTypesBeingIdenticalToFalseReversed' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if (false === $a) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventDocblockTypesBeingSameAsEmptyArrayReversed' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if ([] == $a) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventDocblockTypesBeingIdenticalToEmptyArrayReversed' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param  A $a
                     */
                    function foo($a, $b) : void {
                        if ([] === $a) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'preventTypesBeingIdenticalToEmptyArrayReversed' => [
                'code' => '<?php
                    class A {}

                    function foo(A $a, $b) : void {
                        if ([] === $a) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'secondInterfaceAssertionIsRedundant' => [
                'code' => '<?php
                    interface One {}
                    interface Two {}

                    /**
                     * @param One|Two $value
                     */
                    function isOne($value): void {
                        if ($value instanceof One) {
                            if ($value instanceof One) {}
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'errorAfterStatementThatCannotBeConvertedToAssertion' => [
                'code' => '<?php
                    function a(float $b) : void {
                        if ($b === 0.0) {
                            return;
                        }

                        $a = new stdClass();

                        if ($a) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'noLongerWarnsAboutRedundancyHere' => [
                'code' => '<?php
                    function a(bool $a, bool $b) : void {
                        if ($a || $b) {
                            if ($a) {
                            } elseif ($b) {
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'prohibitFalsyChecksOnPropertiesWithMethodCall' => [
                'code' => '<?php
                    class RequestHeaders {
                        public function has(string $s) : bool {
                            return true;
                        }
                    }

                    class Request {
                        public RequestHeaders $headers;
                        public function __construct(RequestHeaders $headers) {
                            $this->headers = $headers;
                        }
                    }

                    function lag(Request $req) : void  {
                        if ($req->headers && $req->headers->has("foo")) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'prohibitFalsyChecksOnPropertiesWithoutMethodCall' => [
                'code' => '<?php
                    class RequestHeaders {}

                    class Request {
                        public RequestHeaders $headers;
                        public function __construct(RequestHeaders $headers) {
                            $this->headers = $headers;
                        }
                    }

                    function lag(Request $req) : void  {
                        if ($req->headers) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'checkResourceTwice' => [
                'code' => '<?php
                    $fp = tmpfile();

                    if ($fp && is_resource($fp)) {
                        if (is_resource($fp)) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'preventAlwaysReturningInt' => [
                'code' => '<?php
                    function returnsInt(): int {
                        return 3;
                    }

                    if (is_int(returnsInt())) {}',
                'error_message' => 'RedundantCondition',
            ],
            'preventAlwaysReturningSpecificInt' => [
                'code' => '<?php
                    /**
                     * @return 3|4
                     */
                    function returnsInt(): int {
                        return rand(0, 1) ? 3 : 4;
                    }

                    if (is_int(returnsInt())) {}',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'preventNotAlwaysReturningInt' => [
                'code' => '<?php
                    function returnsInt(): int {
                        return 3;
                    }

                    if (!is_int(returnsInt())) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'classAlwaysParent' => [
                'code' => '<?php
                    class AParent {}

                    class A extends AParent {
                        public static function load() : A {
                            return new A();
                        }
                    }

                    $a = A::load();

                    if ($a instanceof AParent) {}',
                'error_message' => 'RedundantCondition',
            ],
            'staticClassIsAlwaysNull' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        /**
                         * @return ?static
                         */
                        public static function load() {
                            return rand(0, 1)
                                ? null
                                : new static();
                        }
                    }

                    $a = A::load();

                    if ($a && $a instanceof A) {}',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'classStringNotEmpty' => [
                'code' => '<?php
                    function foo(object $o) : void {
                        $oc = get_class($o);
                        if ($oc) {}
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'leftCannotBeTrue' => [
                'code' => '<?php
                    /** @psalm-type F = ""|"0" */
                    /**
                     * @param F $a
                     * @param F $b
                     */
                    function foo(string $a, string $b): void {
                        if ($a || $b) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'rightCannotBeTrue' => [
                'code' => '<?php
                    /** @param false $a */
                    function foo(bool $a): void {
                        if (rand(0, 1) || $a) {
                            echo "a or b";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'OrTrue' => [
                'code' => '<?php
                    if(rand(0,1) || true){}',
                'error_message' => 'RedundantCondition',
            ],
            'AndTrue' => [
                'code' => '<?php
                    if(rand(0,1) && true){}',
                'error_message' => 'RedundantCondition',
            ],
            'OrFalse' => [
                'code' => '<?php
                    if(rand(0,1) || false){}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'AndFalse' => [
                'code' => '<?php
                    if(rand(0,1) && false){}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'alwaysTrueAssign' => [
                'code' => '<?php
                    class A{
                        public function get(): stdClass{ return new stdClass;}
                    }
                    $a = new A();

                    if ($c = $a->get()){


                    }
                    ',
                'error_message' => 'RedundantCondition',
            ],
            'secondFalsyTwiceWithoutChange' => [
                'code' => '<?php
                    /**
                     * @param array{a?:int,b?:string} $p
                     */
                    function f(array $p) : void {
                        if (!$p) {
                            throw new RuntimeException("");
                        }
                        assert(!!$p);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'secondFalsyTwiceWithoutChangeWithElse' => [
                'code' => '<?php
                    /**
                     * @param array{a?:int,b?:string} $p
                     */
                    function f(array $p) : void {
                        if (!$p) {
                            throw new RuntimeException("");
                        } else {}
                        assert(!!$p);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'from_docblock should be kept when removing types' => [
                'code' => '<?php
                    /**
                     * @see https://github.com/vimeo/psalm/issues/8932
                     *
                     * @param array|null $value
                     *
                     * @return null
                     */
                    function reverseTransform($value)
                    {
                        if (null === $value) {
                            return null;
                        }

                        if (!\is_array($value)) {
                            throw new \Exception("array");
                        }

                        return null;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'array_key_exists_int_string_juggle' => [
                'code' => '<?php
                    /**
                     * @var string[] $a
                     */

                    if (array_key_exists("10", $a) && array_key_exists(10, $a)) {}',
                'error_message' => 'RedundantCondition',
            ],
            'instanceofOfALiteralClassStringAlreadyImplied' => [
                'code' => '<?php
                    interface I {}

                    function f(I $o): void {
                        $class = I::class;
                        if ($o instanceof $class) {
                            echo "yes";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'instanceofOfAClassAlreadyImplied' => [
                'code' => '<?php
                    class C {}

                    function f(C $o): void {
                        if ($o instanceof C) {
                            echo "yes";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'instanceofOfAParentInterfaceAlreadyImplied' => [
                'code' => '<?php
                    interface I {}
                    interface J extends I {}

                    function f(J $o): void {
                        if ($o instanceof I) {
                            echo "yes";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'instanceofOfAnInterfaceAlreadyImplied' => [
                'code' => '<?php
                    interface I {}

                    function f(I $o): void {
                        if ($o instanceof I) {
                            echo "yes";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'assertionOfAFinalClassAlreadyImplied' => [
                'code' => '<?php
                    interface Comparable {
                        /** @psalm-assert-if-true static $object */
                        public function equals(Comparable $object): bool;
                    }

                    final class Money implements Comparable {
                        public function equals(Comparable $object): bool {
                            return $object instanceof self;
                        }
                    }

                    function f(Money $left, Money $right): void {
                        if ($left->equals($right)) {
                            echo "yes";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:29 - Type Money for $right is always Money',
            ],
            'assignedArrayOffsetCheckedTwice' => [
                'code' => '<?php
                    /** @param array<int, string|int> $arr */
                    function foo(array $arr): void {
                        if (($y = $arr)
                            && is_string($y[0])
                            && is_string($y[0])
                        ) {
                            echo $y[0];
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'coalesceOfAListOffsetThatAlwaysExists' => [
                'code' => '<?php
                    function f(string $q): string {
                        $a = explode(",", $q);

                        return $a[0] ?? "";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Docblock-defined type string for $a[0] is always isset',
            ],
            'coalesceOfAnArrayShapeKeyThatAlwaysExists' => [
                'code' => '<?php
                    function f(): string {
                        $a = ["k" => "v"];

                        return $a["k"] ?? "x";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Type \'v\' for $a[\'k\'] is always isset',
            ],
            'issetOfAnArrayShapeKeyThatAlwaysExists' => [
                'code' => '<?php
                    function f(): string {
                        $a = ["k" => "v"];

                        return isset($a["k"]) ? $a["k"] : "x";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Type \'v\' for $a[\'k\'] is always isset',
            ],
            'negatedIssetOfAnArrayShapeKeyThatAlwaysExists' => [
                'code' => '<?php
                    function f(): string {
                        $a = ["k" => "v"];

                        if (!isset($a["k"])) {
                            return "x";
                        }

                        return $a["k"];
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Type \'v\' for $a[\'k\'] is always isset, so its negation can never be true',
            ],
            'negatedIssetOfAPregMatchGroupThatIsAlwaysThereAfterAComparisonToOne' => [
                'code' => '<?php
                    function f(string $s): string {
                        if (preg_match("/^(a*)?(b*)?$/", $s, $m) !== 1 || !isset($m[1]) || $m[1] === "") {
                            return "";
                        }

                        return $m[1];
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:75 - Type string for $m[1] is always isset, so its negation can never be true',
            ],
            'issetOfAnArrayShapeKeyThatAlwaysExistsFromADocblock' => [
                'code' => '<?php
                    /** @param array{k: int} $a */
                    function f(array $a): int {
                        return $a["k"] ?? 0;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'repeatedPathBelowAnAssignedVariableInAnAndChainIsStillRedundant' => [
                'code' => '<?php
                    declare(strict_types=1);

                    /** @return array{x: int|null}|null */
                    function f(): ?array {
                        return null;
                    }

                    function g(): void {
                        if (($a = f()) && $a["x"] !== null && $a["x"] !== null) {
                            echo 1;
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:10:63',
            ],
            'identicalComparisonOfAShapeWithAListOfOtherValuesIsImpossible' => [
                'code' => '<?php
                    /** @param list<int<1, max>> $ints */
                    function f(string $s, array $ints): bool {
                        return [$s] === $ints;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - list{string} cannot be identical to list<int<1, max',
            ],
            'identicalComparisonOfShapesWithOtherKeysIsImpossible' => [
                'code' => '<?php
                    function f(): bool {
                        return ["a" => 1] === ["b" => 1];
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - array{b: 1} cannot be identical to array{a: 1',
            ],
            'identicalComparisonOfAShapeWithAMapOfOtherValuesIsImpossible' => [
                'code' => '<?php
                    /** @param array<string, string> $map */
                    function f(int $i, array $map): bool {
                        return ["id" => $i] === $map;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - array{id: int} cannot be identical to array<string, string',
            ],
            'identicalComparisonOfAListWithAShapeThatSkipsAnIndexIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $list
                     * @param array{0: int, 2: int} $shape
                     */
                    function f(array $list, array $shape): bool {
                        return $list === $shape;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'identicalComparisonOfAListWithAShapeWhoseSkippedItemIsOfAnotherTypeIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $list
                     * @param array{0: int, 1?: string, 2: int} $shape
                     */
                    function f(array $list, array $shape): bool {
                        return $list === $shape;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'issetOfAnOffsetWhoseKeyTheConditionDoesNotChange' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a, int $i, int $j): void {
                        if (isset($a[$i]) && ++$j && isset($a[$i])) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - $a[$i] is isset has already been asserted',
            ],
            'propertyThatAMethodCalledInTheConditionDoesNotWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function reset(): bool {
                            $this->m = 0;
                            return true;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && $c->reset() && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - $c->n has already been asserted',
            ],
            'propertyAssertedAgainNextToAnOrOfAndsTooLargeToNegate' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function reset(): bool {
                            $this->m = 0;
                            return true;
                        }
                    }

                    function f(Counter $c, int $x1, int $y1, int $x2, int $y2, int $x3, int $y3, int $x4, int $y4, int $x5, int $y5, int $x6, int $y6): void {
                        if ($c->n && $c->reset() && $c->n && ($x1 > 1 && $y1 > 1
                            || $x2 > 1 && $y2 > 1
                            || $x3 > 1 && $y3 > 1
                            || $x4 > 1 && $y4 > 1
                            || $x5 > 1 && $y5 > 1
                            || $x6 > 1 && $y6 > 1)
                        ) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - $c->n has already been asserted',
            ],
            'propertyThatAMethodCalledBeforeTheConditionDoesNotWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function reset(): void {
                            $this->m = 0;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n) {
                            $c->reset();

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:33',
            ],
            'propertyThatAMethodOfAnotherObjectWrites' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int> */
                        public array $items = [];

                        public function reset(): bool {
                            $this->items = [];
                            return true;
                        }
                    }

                    function f(C $c): void {
                        if (isset($c->items[0]) && (new C())->reset() && isset($c->items[0])) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - $c->items[0] is isset has already been asserted',
            ],
            'propertyThatAPrivateMethodOfTheMethodCalledDoesNotWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function resetIndirect(): bool {
                            $this->doReset();
                            return true;
                        }

                        private function doReset(): void {
                            $this->m = 0;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->n && $c->resetIndirect() && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29 - $c->n has already been asserted',
            ],
            'propertyOfAnObjectAPropertyHoldsThatAPrivateMethodOfTheMethodCalledWritesKeepsTheOthers' => [
                'code' => '<?php
                    final class Inner {
                        public int $a = 1;
                        public int $b = 1;
                    }

                    final class Outer {
                        public Inner $inner;

                        public function __construct() {
                            $this->inner = new Inner();
                        }

                        public function resetIndirect(): bool {
                            $this->doReset();
                            return true;
                        }

                        private function doReset(): void {
                            $this->inner->a = 0;
                        }
                    }

                    function f(Outer $o): void {
                        if ($o->inner->b) {
                            $o->resetIndirect();

                            if ($o->inner->b) {
                                echo "if";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:28:33 - $o->inner->b has already been asserted',
            ],
            'propertyOfAHeldObjectThatAMethodOfItCalledByACalledMethodOnlyReadsKeepsItsType' => [
                'code' => '<?php
                    final class Machine {
                        public int $coins = 0;

                        public function getCoins(): int {
                            return $this->coins;
                        }
                    }

                    final class Shop {
                        public function __construct(private Machine $machine) {}

                        private function peek(): int {
                            return $this->machine->getCoins();
                        }

                        public function sell(): string {
                            $this->machine->coins = 2;
                            $this->peek();

                            return $this->machine->coins === 0 ? "empty" : "not empty";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:36 - 0 cannot be identical to 2',
                'error_levels' => ['UnusedMethodCall'],
                'php_version' => '8.0',
            ],
            'otherPropertyOfAHeldObjectThatAMethodOfItCalledByACalledMethodWritesIsKept' => [
                'code' => '<?php
                    final class Inner {
                        public int $a = 1;
                        public int $b = 1;

                        public function resetA(): void {
                            $this->a = 0;
                        }
                    }

                    final class Outer {
                        public function __construct(public Inner $inner) {}

                        public function resetIndirect(): bool {
                            $this->inner->resetA();
                            return true;
                        }
                    }

                    function f(Outer $o): void {
                        if ($o->inner->b) {
                            $o->resetIndirect();

                            if ($o->inner->b) {
                                echo "if";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:33 - $o->inner->b has already been asserted',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAnArgumentThatAFunctionDoesNotWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;
                    }

                    function resetM(Counter $c): bool {
                        $c->m = 0;
                        return true;
                    }

                    function f(Counter $c): void {
                        if ($c->n && resetM($c) && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - $c->n has already been asserted',
            ],
            'propertyThatAMethodPassingThisToAFunctionDoesNotWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;

                        public function resetM(): void {
                            resetM($this);
                        }
                    }

                    function resetM(Counter $c): void {
                        $c->m = 0;
                    }

                    function f(Counter $c): void {
                        if ($c->n) {
                            $c->resetM();

                            if ($c->n) {
                                echo "if";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:33 - $c->n has already been asserted',
            ],
            'propertyOfAnotherArgumentThatAFunctionWrites' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetSecond(Counter $a, Counter $b): bool {
                        $b->n = 0;
                        return true;
                    }

                    function f(Counter $c, Counter $d): void {
                        if ($c->n && resetSecond($c, $d) && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - $c->n has already been asserted',
            ],
            'propertyOfAnArgumentPassedToAFunctionWritingAnotherProperty' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                        public int $m = 1;
                    }

                    function resetM(Counter $c): bool {
                        $c->m = 0;
                        return true;
                    }

                    function outer(Counter $c): bool {
                        return resetM($c);
                    }

                    function f(Counter $c): void {
                        if ($c->n && outer($c) && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29 - $c->n has already been asserted',
            ],
            'propertyOfAnArgumentAFirstClassCallableIsMadeOfAMethodOf' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;

                        public function resetSelf(): void {
                            $this->n = 0;
                        }
                    }

                    function make(Counter $c): bool {
                        $reset = $c->resetSelf(...);
                        return (bool) rand(0, 1);
                    }

                    function f(Counter $c): void {
                        if ($c->n && make($c) && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - $c->n has already been asserted',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyOfAnArgumentPassedOnAsAnotherArgument' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 1;
                    }

                    function resetC(Counter $c): bool {
                        $c->n = 0;
                        return true;
                    }

                    function resetSecond(Counter $a, Counter $b): bool {
                        return resetC($b);
                    }

                    function f(Counter $c, Counter $d): void {
                        if ($c->n && resetSecond($c, $d) && $c->n) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - $c->n has already been asserted',
            ],
            'propertyOfAnObjectCastFromAnArrayReassignedBeforeACallWritesIt' => [
                'code' => '<?php
                    function write(stdClass $s): void {
                        $s->r = "x";
                    }

                    function f(): string {
                        $s = (object) ["r" => [], "m" => 0];
                        $s->r = "a";
                        write($s);
                        return $s->r . "b";
                    }',
                'error_message' => 'MixedOperand',
            ],
            'issetOfAPropertyThatTheConstructorAssignsThroughAPrivateMethod' => [
                'code' => '<?php
                    final class A {
                        public int $p;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->p = 1;
                        }
                    }

                    function f(A $a): void {
                        if (isset($a->p)) {
                            echo "if";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - Type int for $a->p is always isset',
            ],
            'identicalComparisonOfAShapeWithAShorterOneIsImpossible' => [
                'code' => '<?php
                    function f(): bool {
                        return [1, 2] === [3];
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - list{3} cannot be identical to list{1, 2',
            ],
            'isStringOfALiteralIsImpossible' => [
                'code' => '<?php
                    if (is_string(123)) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - 123 does not contain string',
            ],
            'isStringOfAReturnValueIsImpossible' => [
                'code' => '<?php
                    /** @return 123 */
                    function ret(): int {
                        return 123;
                    }

                    if (is_string(ret())) {
                        echo "never";
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Docblock type 123 does not contain string',
            ],
            'negatedIsStringOfALiteralIsRedundant' => [
                'code' => '<?php
                    if (!is_string(123)) {
                        echo "always";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - 123 can never contain string',
            ],
            'negatedIsObjectOfAnIterableIntersectedWithAClassIsImpossible' => [
                'code' => '<?php
                    /** @param iterable<int, string>&Countable $value */
                    function check($value): void {
                        if (!is_object($value)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negatedIsObjectOfAnIterableIntersectedWithATemplateOfObjectsIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of Countable
                     * @param iterable<int, string>&T $value
                     */
                    function check($value): void {
                        if (!is_object($value)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'destructuringAnIterableIntersectedWithATemplateOfObjects' => [
                'code' => '<?php
                    /**
                     * @template T of Countable
                     * @param iterable<int, string>&T $value
                     */
                    function check($value): void {
                        [$first] = $value;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'negatedInstanceofTraversableOfAnIterableIntersectedWithAClassIsImpossible' => [
                'code' => '<?php
                    /** @param iterable<int, string>&Countable $value */
                    function check($value): void {
                        if (!$value instanceof Traversable) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negatedIsArrayOfAScalarIsRedundant' => [
                'code' => '<?php
                    /** @param scalar $value */
                    function check($value): void {
                        if (!is_array($value)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'methodNameOfANativeCallableArrayIsAString' => [
                'code' => '<?php
                    function check(callable $value): void {
                        if (!is_string($value) && !is_object($value) && is_string($value[1])) {
                            echo $value[1];
                        }
                    }',
                'error_message' => 'RedundantCondition - ',
            ],
            'negatedIsStringOfAReturnValueIsRedundant' => [
                'code' => '<?php
                    /** @return 123 */
                    function ret(): int {
                        return 123;
                    }

                    if (!is_string(ret())) {
                        echo "always";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:26 - Docblock type 123 can never contain string',
            ],
            'isFloatOfAFloatIsRedundant' => [
                'code' => '<?php
                    function f(float $f): void {
                        if (is_float($f)) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type float for $f is always float',
            ],
            'isFloatOfADocblockFloatIsRedundant' => [
                'code' => '<?php
                    /** @param float $f */
                    function f($f): void {
                        if (is_float($f)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'isFloatOfADocblockFloatAlreadyCheckedIsRedundant' => [
                'code' => '<?php
                    /** @param float $f */
                    function f($f): void {
                        if (!is_float($f)) {
                            throw new Exception();
                        }

                        if (is_float($f)) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'isIntOfAPowOfIntLiteralsIsRedundant' => [
                'code' => '<?php
                    function f(): void {
                        $i = pow(2, 31);
                        if (is_int($i)) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type 2147483648 for $i is always int',
            ],
            'gettypeOfALiteralIsImpossible' => [
                'code' => '<?php
                    if (gettype(123) === "string") {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - 123 does not contain string',
            ],
            'gettypeOfAReturnValueIsImpossible' => [
                'code' => '<?php
                    /** @return 123 */
                    function ret(): int {
                        return 123;
                    }

                    if (gettype(ret()) === "string") {
                        echo "never";
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Docblock type 123 does not contain string',
            ],
            'negatedGettypeOfAReturnValueIsRedundant' => [
                'code' => '<?php
                    /** @return 123 */
                    function ret(): int {
                        return 123;
                    }

                    if (gettype(ret()) !== "string") {
                        echo "always";
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Docblock type 123 can never contain string',
            ],
            'typeCheckOfACalculationWithADocblockIntIsImpossible' => [
                'code' => '<?php
                    /** @param int $d */
                    function f($d): void {
                        if (is_string($d * 2)) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Docblock type int does not contain string',
            ],
            'negatedTypeCheckOfACalculationWithADocblockIntIsRedundant' => [
                'code' => '<?php
                    /** @param int $d */
                    function f($d): void {
                        if (!is_string($d * 2)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Docblock type int can never contain string',
            ],
            'gettypeOfALiteralThatHoldsIsRedundant' => [
                'code' => '<?php
                    if (gettype(123) === "integer") {
                        echo "always";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - 123 always contains int',
            ],
            'getDebugTypeOfAReturnValueIsImpossible' => [
                'code' => '<?php
                    /** @return 123 */
                    function ret(): int {
                        return 123;
                    }

                    if (get_debug_type(ret()) === "string") {
                        echo "never";
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Docblock type 123 does not contain string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getDebugTypeOfALiteralThatHoldsIsRedundant' => [
                'code' => '<?php
                    if (get_debug_type(123) === "int") {
                        echo "always";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - 123 always contains int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isFloatOfAnIntLiteralIsImpossible' => [
                'code' => '<?php
                    if (is_float(1)) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - 1 does not contain float',
            ],
            'instanceofOfAReturnValueOfAnotherFinalClassIsImpossible' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function a(): A {
                        return new A();
                    }

                    if (a() instanceof B) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - A does not contain B',
            ],
            'instanceofOfANullableReturnValueOfAnotherFinalClassIsImpossible' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function a(): ?A {
                        return null;
                    }

                    if (a() instanceof B) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - A|null does not contain B',
            ],
            'negatedInstanceofOfAReturnValueOfAnotherFinalClassIsRedundant' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function a(): A {
                        return new A();
                    }

                    if (!(a() instanceof B)) {
                        echo "always";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:27 - A can never contain B',
            ],
            'instanceofOfAReturnValueOfItsClassIsRedundant' => [
                'code' => '<?php
                    final class A {}

                    function a(): A {
                        return new A();
                    }

                    if (a() instanceof A) {
                        echo "always";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - A always contains A',
            ],
            'instanceofOfANeverValueIsImpossible' => [
                'code' => '<?php
                    function f(?int $x): void {
                        if (!is_array($x)) {
                            return;
                        }
                        if ($x instanceof DateTimeImmutable) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Type never'
                    . ' for $x is never DateTimeImmutable',
                'error_levels' => ['RedundantCondition'],
            ],
            'arrayIsListOfANonEmptyArrayOfStringKeysIsImpossible' => [
                'code' => '<?php
                    /** @return non-empty-array<string, string> */
                    function getMap(): array {
                        return ["a" => "b"];
                    }

                    if (array_is_list(getMap())) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - non-empty-array<string, string> does not contain list<mixed',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfADocblockListShortenedByAnotherCountIsRedundantGivenItsDocblock' => [
                'code' => '<?php
                    /** @param list{0: string, 1?: int, 2?: bool} $row */
                    function f(array $row): void {
                        if (count($row) === 3) {
                            return;
                        }

                        if (array_is_list($row)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfADocblockListShortenedByASmallerCountIsRedundantGivenItsDocblock' => [
                'code' => '<?php
                    /** @param list<string> $row */
                    function f(array $row): void {
                        if (count($row) >= 3) {
                            return;
                        }

                        if (array_is_list($row)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfACountedDocblockListIsRedundantGivenItsDocblock' => [
                'code' => '<?php
                    /** @param list<string> $row */
                    function f(array $row): void {
                        if (count($row) !== 3) {
                            return;
                        }

                        if (array_is_list($row)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedInstanceofOfAReturnValueOfItsClassIsImpossible' => [
                'code' => '<?php
                    final class A {}

                    function a(): A {
                        return new A();
                    }

                    if (!(a() instanceof A)) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:27 - !A does not contain A',
            ],
        ];
    }
}

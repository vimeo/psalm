<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Perf\Collector;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NotNestedAssertions;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Tests\fixtures\Algebra\CountingAssertion;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;

use function array_map;
use function implode;
use function intdiv;
use function json_encode;
use function preg_match;
use function range;
use function spl_object_id;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class AlgebraTest extends TestCase
{
    #[DataProvider('providerNestedAssertionNegations')]
    public function testNestedAssertionsPreserveBinaryLiterals(bool $negated): void
    {
        $strings = [];
        foreach (["\xFF\xFE", "\xFE\xFF", "\u{FFFD}\u{FFFD}"] as $value) {
            $assertions = ['$s' => [[new IsIdentical(TLiteralString::make($value))]]];
            $assertion = $negated ? new NotNestedAssertions($assertions) : new NestedAssertions($assertions);
            $string = (string) $assertion;
            self::assertSame($string, (string) $assertion);
            self::assertNotSame($string, (string) $assertion->getNegation());
            self::assertSame($string, (string) $assertion->getNegation()->getNegation());
            self::assertSame(1, preg_match('/^[\x20-\x7E]+$/D', $string));
            foreach ($strings as $previous) {
                self::assertNotSame($previous, $string);
            }
            $strings[] = $string;
        }
    }

    #[DataProvider('providerNestedAssertionNegations')]
    public function testNestedAssertionsPreserveBinaryVariableNames(bool $negated): void
    {
        $strings = [];
        foreach (["$\xFF\xFE", "$\xFE\xFF", "$\u{FFFD}\u{FFFD}"] as $variable) {
            $assertions = [$variable => [[new IsType(new TString())]]];
            $assertion = $negated ? new NotNestedAssertions($assertions) : new NestedAssertions($assertions);
            $string = (string) $assertion;
            self::assertSame($string, (string) $assertion);
            foreach ($strings as $previous) {
                self::assertNotSame($previous, $string);
            }
            $strings[] = $string;
        }
    }

    #[DataProvider('providerNestedAssertionNegations')]
    public function testNestedAssertionsKeepValidUtf8Output(bool $negated): void
    {
        $assertions = ['$s' => [[new IsIdentical(TLiteralString::make("é/\"\\\n"))]]];
        $assertion = $negated ? new NotNestedAssertions($assertions) : new NestedAssertions($assertions);
        self::assertSame(
            ($negated ? '!@' : '@') . json_encode(['$s' => [["=\"é/\\\"\\\\\\n\""]]], JSON_THROW_ON_ERROR),
            (string) $assertion,
        );
    }

    #[DataProvider('providerNestedAssertionNegations')]
    public function testNestedAssertionsOfDifferentClassesWithTheSamePropertiesDiffer(bool $negated): void
    {
        $is_int = ['$x' => [[new IsType(new TInt())]]];
        $is_not_int = ['$x' => [[new IsNotType(new TInt())]]];

        self::assertNotSame(
            (string) ($negated ? new NotNestedAssertions($is_int) : new NestedAssertions($is_int)),
            (string) ($negated ? new NotNestedAssertions($is_not_int) : new NestedAssertions($is_not_int)),
        );
    }

    public function testEqualityAssertionsOfTypesWithTheSameAssertionStringDiffer(): void
    {
        $class_string_a = new TClassString('A', new TNamedObject('A'));
        $class_string_b = new TClassString('B', new TNamedObject('B'));
        $long_a = TLiteralString::make(str_repeat('x', 100) . 'a');
        $long_b = TLiteralString::make(str_repeat('x', 100) . 'b');

        foreach ([IsIdentical::class, IsNotIdentical::class, IsLooselyEqual::class, IsNotLooselyEqual::class] as $class) {
            foreach ([[$class_string_a, $class_string_b], [$long_a, $long_b]] as [$type_a, $type_b]) {
                $assertion_a = new $class($type_a);
                $assertion_b = new $class($type_b);

                self::assertNotSame((string) $assertion_a, (string) $assertion_b);
                self::assertTrue($assertion_a->getNegation()->isNegationOf($assertion_a));
                self::assertFalse($assertion_b->getNegation()->isNegationOf($assertion_a));
            }
        }
    }

    /**
     * @return array<string, array{bool}>
     * @psalm-pure
     */
    public static function providerNestedAssertionNegations(): array
    {
        return ['positive' => [false], 'negative' => [true]];
    }

    public function testNegateFormula(): void
    {
        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()]], 1, 1),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(1, $negated_formula);
        $this->assertSame('!$a', (string)$negated_formula[0]);

        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()], '$b' => ['!falsy' => new Truthy()]], 1, 1),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(2, $negated_formula);
        $this->assertSame('!$a', (string)$negated_formula[0]);
        $this->assertSame('!$b', (string)$negated_formula[1]);

        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()]], 1, 1),
            new Clause(['$b' => ['!falsy' => new Truthy()]], 1, 2),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(1, $negated_formula);
        $this->assertSame('(!$a) || (!$b)', (string)$negated_formula[0]);

        $a1 = new IsType(new TInt());
        $a2 = new IsType(new TString());

        $formula = [
            new Clause(
                [
                    '$a' => [(string)$a1 => $a1, (string)$a2 => $a2],
                    '$b' => ['!falsy' => new Truthy()],
                ],
                1,
                1,
            ),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(3, $negated_formula);
        $this->assertSame('$a is not int', (string)$negated_formula[0]);
        $this->assertSame('$a is not string', (string)$negated_formula[1]);
        $this->assertSame('!$b', (string)$negated_formula[2]);
    }

    public function testNegateFormulaWithUnreconcilableTerm(): void
    {
        $a1 = new IsType(new TInt());
        $formula = [
            new Clause(['$a' => [(string)$a1 => $a1]], 1, 1),
            new Clause(['$b' => [(string)$a1 => $a1]], 1, 2, false, false),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(2, $negated_formula);
        $this->assertSame('($a is not int) || ($b is not int)', (string)$negated_formula[0]);
        $this->assertTrue($negated_formula[1]->wedge);

        $negated_formula = Algebra::negateFormula($formula, true);

        $this->assertCount(1, $negated_formula);
        $this->assertSame('$a is not int', (string)$negated_formula[0]);
    }

    public function testNegateFormulaWithNonLiteralEquality(): void
    {
        $a1 = new IsIdentical(new TString());
        $formula = [
            new Clause(['$a' => [(string)$a1 => $a1], '$b' => ['!falsy' => new Truthy()]], 1, 1),
        ];

        $negated_formula = Algebra::negateFormula($formula);

        $this->assertCount(2, $negated_formula);
        $this->assertSame('!$b', (string)$negated_formula[0]);
        $this->assertTrue($negated_formula[1]->wedge);

        $this->assertSame([true], array_map(
            static fn(Clause $clause): bool => $clause->wedge,
            Algebra::negateFormula($negated_formula),
        ));

        $this->assertSame([true], array_map(
            static fn(Clause $clause): bool => $clause->wedge,
            Algebra::negateFormula($formula, true),
        ));
    }

    public function testNegateFormulaOfOneClauseKeepsContradictoryUnitClauses(): void
    {
        $is_int = new IsType(new TInt());
        $is_not_int = new IsNotType(new TInt());

        $formula = [
            new Clause(['$a' => [(string)$is_int => $is_int, (string)$is_not_int => $is_not_int]], 1, 1),
        ];

        $this->assertSame(
            ['$a is not int', '$a is int'],
            self::clauseStrings(Algebra::negateFormula($formula)),
        );
    }

    public function testNegateFormulaOfOneClauseDropsDuplicateNegations(): void
    {
        $formula = [
            new Clause(
                [
                    '$a' => ['!falsy' => new Truthy(), 'truthy' => new Truthy()],
                    '$b' => ['!falsy' => new Truthy()],
                ],
                1,
                1,
            ),
        ];

        $this->assertSame(['!$a', '!$b'], self::clauseStrings(Algebra::negateFormula($formula)));
    }

    public function testNegateFormulaOfOneClauseOfMoreThanMaxFormulaClausesUnknownPossibilities(): void
    {
        // simplifyCNF() returns more than MAX_FORMULA_CLAUSES clauses of unknown expressions as they are
        $possibilities = ['*a0' => ['!falsy' => new Truthy(), 'truthy' => new Truthy()]];

        foreach (range(1, Algebra::MAX_FORMULA_CLAUSES) as $i) {
            $possibilities['*a' . $i] = ['!falsy' => new Truthy()];
        }

        $this->assertCount(
            Algebra::MAX_FORMULA_CLAUSES + 2,
            Algebra::negateFormula([new Clause($possibilities, 1, 1)]),
        );
    }

    public function testNegateFormulaGivesUpBeforeNegatingEveryClause(): void
    {
        $clauses = [];

        foreach (range(1, 20) as $i) {
            $a = new CountingAssertion('a');
            $b = new CountingAssertion('b');
            $clauses[] = new Clause(['$v' . $i => ['a' => $a, 'b' => $b]], 1, $i);
        }

        CountingAssertion::resetNegations();

        try {
            Algebra::negateFormula($clauses);
            $this->fail('2^20 combinations are too many');
        } catch (ComplicatedExpressionException) {
            // those of the last clause
            $this->assertSame(2, CountingAssertion::getNegations());
        }
    }

    public function testNegateFormulaCountsTheImpossibilitiesOfTheLastClause(): void
    {
        $literals = array_map(static fn(int $i): Assertion => new IsType(new TLiteralInt($i)), range(1, 100));
        $many = self::clause(['$a' => $literals, '$b' => [new Truthy()]]);
        // `$b === $string` can't be negated: 1 * 101 * 101 combinations, not 2 * 101 * 101
        $half_negated = self::clause(['$b' => [new IsIdentical(new TString()), new Truthy()]]);

        $negated = Algebra::negateFormula([$many, $many, $half_negated]);

        $this->assertCount(2, $negated);
        $this->assertSame('!$b', (string) $negated[0]);
        $this->assertTrue($negated[1]->wedge);

        $this->expectException(ComplicatedExpressionException::class);
        Algebra::negateFormula([$half_negated, $many, $many]);
    }

    public function testNegateFormulaEndingWithAWedgeIsNeverTooComplicated(): void
    {
        $many = self::clause(['$a' => array_map(
            static fn(int $i): Assertion => new IsType(new TLiteralInt($i)),
            range(1, 200),
        )]);

        $negated = Algebra::negateFormula([$many, $many, $many, new Clause($many->possibilities, 1, 1, true)]);

        $this->assertCount(1, $negated);
        $this->assertTrue($negated[0]->wedge);
    }

    public function testExactNegationDoesNotCountTheClausesItLeavesOut(): void
    {
        $many = ['$a' => []];

        foreach (range(1, 200) as $i) {
            $assertion = new IsType(new TLiteralInt($i));
            $many['$a'][(string) $assertion] = $assertion;
        }

        $formula = [
            new Clause($many, 1, 1, false, false),
            new Clause($many, 1, 2, false, false),
            new Clause($many, 1, 3, false, false),
            self::clause(['$b' => [new Truthy()]]),
        ];

        $this->assertSame(['!$b'], self::clauseStrings(Algebra::negateFormula($formula, true)));

        $this->expectException(ComplicatedExpressionException::class);
        Algebra::negateFormula($formula);
    }

    public function testClauseWithOnlyOtherIdsOrFlagsKeepsItsNegation(): void
    {
        $clause = (new Clause(['$a' => ['a' => new CountingAssertion('a')]], 1, 1))->calculateNegation();

        CountingAssertion::resetNegations();

        $this->assertNotNull($clause->withConditionalId(1, 2)->calculateNegation()->impossibilities);
        $generated = $clause->asGenerated();
        $this->assertTrue($generated->generated);
        $this->assertFalse($clause->generated);
        $this->assertSame($clause->hash, $generated->hash);
        $this->assertNotNull($generated->calculateNegation()->impossibilities);
        $this->assertSame(0, CountingAssertion::getNegations());
    }

    public function testClauseOfAnotherConditionalIsTheSameAsOneMadeForIt(): void
    {
        $possibilities = ['$b' => ['!falsy' => new Truthy()], '$a' => ['falsy' => new Falsy()]];

        foreach ([[1, 1], [1, 3], [3, 1], [3, 3]] as [$conditional_id, $object_id]) {
            foreach ([[false, true], [false, false], [true, true]] as [$wedge, $reconcilable]) {
                $clause = new Clause($possibilities, $conditional_id, $object_id, $wedge, $reconcilable, true);
                $expected = new Clause(
                    $possibilities,
                    $conditional_id === 1 ? 2 : 3,
                    $object_id === 1 ? 2 : 3,
                    $wedge,
                    $reconcilable,
                    true,
                );

                $this->assertEquals($expected, $clause->withConditionalId(1, 2));
            }
        }
    }

    public function testDistinctSyntheticConditionsUseIdsOutsideTheObjectIdRange(): void
    {
        $first = Algebra::negateFormula([])[0];
        $second = Algebra::negateFormula([])[0];

        $this->assertLessThan(0, $first->creating_conditional_id);
        $this->assertNotSame($first->hash, $second->hash);
    }

    public function testCombinatorialExpansion(): void
    {
        $dnf = '<?php ($b0 === true && $b4 === true && $b8 === true)
                  || ($b0 === true && $b1 === true && $b2 === true)
                  || ($b0 === true && $b3 === true && $b6 === true)
                  || ($b1 === true && $b4 === true && $b7 === true)
                  || ($b2 === true && $b5 === true && $b8 === true)
                  || ($b2 === true && $b4 === true && $b6 === true)
                  || ($b3 === true && $b4 === true && $b5 === true)
                  || ($b6 === true && $b7 === true && $b8 === true);';

        $dnf_stmt = StatementsProvider::parseStatements($dnf, 7_04_00)[0];

        $this->assertInstanceOf(PhpParser\Node\Stmt\Expression::class, $dnf_stmt);

        $file_analyzer = new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');
        $file_analyzer->context = new Context();
        $statements_analyzer = new StatementsAnalyzer($file_analyzer, new NodeDataProvider(), false);

        $dnf_clauses = FormulaGenerator::getFormula(
            spl_object_id($dnf_stmt->expr),
            spl_object_id($dnf_stmt->expr),
            $dnf_stmt->expr,
            null,
            $statements_analyzer,
        );

        // 3^8 = 6 561 combinations, of which 229 are distinct
        $this->assertCount(229, $dnf_clauses);

        $simplified_dnf_clauses = Algebra::simplifyCNF($dnf_clauses);

        $this->assertCount(23, $simplified_dnf_clauses);
    }

    public function testContainsClause(): void
    {
        $this->assertTrue(
            (new Clause(
                [
                    '$a' => ['!falsy' => new Truthy()],
                    '$b' => ['!falsy' => new Truthy()],
                ],
                1,
                1,
            ))->contains(
                new Clause(
                    [
                        '$a' => ['!falsy' => new Truthy()],
                    ],
                    1,
                    1,
                ),
            ),
        );

        $this->assertFalse(
            (new Clause(
                [
                    '$a' => ['!falsy' => new Truthy()],
                ],
                1,
                1,
            ))->contains(
                new Clause(
                    [
                        '$a' => ['!falsy' => new Truthy()],
                        '$b' => ['!falsy' => new Truthy()],
                    ],
                    1,
                    1,
                ),
            ),
        );
    }

    public function testSimplifySimpleCNF(): void
    {
        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()]], 1, 1),
            new Clause(['$a' => ['falsy' => new Falsy()], '$b' => ['falsy' => new Falsy()]], 1, 2),
        ];

        $simplified_formula = Algebra::simplifyCNF($formula);

        $this->assertCount(2, $simplified_formula);
        $this->assertSame('$a', (string)$simplified_formula[0]);
        $this->assertSame('!$b', (string)$simplified_formula[1]);
    }

    public function testSimplifyCNFWithOneUselessTerm(): void
    {
        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()], '$b' => ['!falsy' => new Truthy()]], 1, 1),
            new Clause(['$a' => ['falsy' => new Falsy()], '$b' => ['!falsy' => new Truthy()]], 1, 2),
        ];

        $simplified_formula = Algebra::simplifyCNF($formula);

        $this->assertCount(1, $simplified_formula);
        $this->assertSame('$b', (string)$simplified_formula[0]);
    }

    public function testSimplifyCNFWithNonUselessTerm(): void
    {
        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()], '$b' => ['!falsy' => new Truthy()]], 1, 1),
            new Clause(['$a' => ['falsy' => new Falsy()], '$b' => ['falsy' => new Falsy()]], 1, 2),
        ];

        $simplified_formula = Algebra::simplifyCNF($formula);

        $this->assertCount(2, $simplified_formula);
        $this->assertSame('($a) || ($b)', (string)$simplified_formula[0]);
        $this->assertSame('(!$a) || (!$b)', (string)$simplified_formula[1]);
    }

    public function testSimplifyCNFWithUselessTermAndOneInMiddle(): void
    {
        $formula = [
            new Clause(['$a' => ['!falsy' => new Truthy()], '$b' => ['!falsy' => new Truthy()]], 1, 1),
            new Clause(['$b' => ['!falsy' => new Truthy()]], 1, 2),
            new Clause(['$a' => ['falsy' => new Falsy()], '$b' => ['!falsy' => new Truthy()]], 1, 3),
        ];

        $simplified_formula = Algebra::simplifyCNF($formula);

        $this->assertCount(1, $simplified_formula);
        $this->assertSame('$b', (string)$simplified_formula[0]);
    }

    public function testSimplifyCNFKeepsAFormulaOfTheMostCombinations(): void
    {
        $this->assertCount(
            Algebra::MAX_COMBINATIONS,
            Algebra::simplifyCNF(self::truthyVariables(Algebra::MAX_COMBINATIONS)),
        );
    }

    public function testSimplifyCNFGivesUpOnAFormulaOfMoreCombinations(): void
    {
        $this->assertCount(0, Algebra::simplifyCNF(self::truthyVariables(Algebra::MAX_COMBINATIONS + 1)));
    }

    public function testCombinationLimitStaysWhereSimplifyCnfTakesSeconds(): void
    {
        $this->assertLessThanOrEqual(
            65_536,
            Algebra::MAX_COMBINATIONS,
            'simplifyCNF() took seconds on the formula of 65,536 clauses of https://psalm.dev/r/216f362ea6, and many'
                . ' minutes with one more clause',
        );
    }

    public function testSimplifyCNFOnlyComparesTheDistinctPossibilitiesOfAVariable(): void
    {
        // `($v0 is a && $v0 is b) || ($v1 is a && $v1 is b) || …`: a clause for each choice of one side of every `&&`
        $clauses = [];

        for ($i = 0; $i < 128; $i++) {
            $possibilities = [];

            for ($var = 0; $var < 7; $var++) {
                $assertion = new CountingAssertion((($i >> $var) & 1) === 1 ? 'a' : 'b');
                $possibilities['$v' . $var] = [(string) $assertion => $assertion];
            }

            $clauses[] = new Clause($possibilities, 1, 1);
        }

        CountingAssertion::resetComparisons();

        $this->assertCount(128, Algebra::simplifyCNF($clauses));
        // each of the 14 possibilities with the two of its variable, for each pass that looks for opposite ones
        $this->assertLessThanOrEqual(56, CountingAssertion::getComparisons());
    }

    public function testSimplifyCNFRemovesAnUnreconcilableClauseTheSameAsAnother(): void
    {
        $a = new Clause(['$a' => ['!falsy' => new Truthy()]], 1, 1);
        $unreconcilable_a = new Clause(['$a' => ['!falsy' => new Truthy()]], 1, 2, false, false);
        $b_or_c = new Clause(['$b' => ['!falsy' => new Truthy()], '$c' => ['!falsy' => new Truthy()]], 1, 3);

        $this->assertSame([$a, $b_or_c], Algebra::simplifyCNF([$a, $unreconcilable_a, $b_or_c]));
        $this->assertSame([$a, $b_or_c], Algebra::simplifyCNF([$unreconcilable_a, $a, $b_or_c]));
    }

    public function testElseifOfSixteenClassComparisonsReachesNoCap(): void
    {
        // https://psalm.dev/r/216f362ea6 used to make a formula of 2^16 clauses
        $classes = array_map(static fn(int $i): string => 'C' . $i, range(1, 16));
        $declarations = array_map(static fn(string $class): string => 'class ' . $class . ' {}', $classes);
        $comparisons = array_map(static fn(string $class): string => '$type === ' . $class . '::class', $classes);

        $this->addFile(
            'somefile.php',
            '<?php
                ' . implode("\n", $declarations) . '

                function f(string $type): void {
                    if ($type === "1") {
                    } elseif (' . implode(' || ', $comparisons) . ') {
                    }
                }',
        );

        Collector::start(null, []);

        try {
            $this->analyzeFile('somefile.php', new Context());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        $this->assertSame([], $result['caps']);
    }

    /**
     * @return list<Clause>
     * @psalm-pure
     */
    private static function truthyVariables(int $count): array
    {
        return array_map(
            static fn(int $i): Clause => new Clause(['$v' . $i => ['!falsy' => new Truthy()]], 1, $i),
            range(1, $count),
        );
    }

    public function testGroupImpossibilities(): void
    {
        $a1 = new IsIdentical(new TArray([Type::getArrayKey(), Type::getMixed()]));

        $clause1 = (new Clause(
            [
                '$a' => [(string)$a1 => $a1],
            ],
            1,
            2,
            false,
            true,
            true,
            [],
        ))->calculateNegation();

        $a2 = new IsIsset();

        $clause2 = (new Clause(
            [
                '$b' => [(string)$a2 => $a2],
            ],
            1,
            2,
            false,
            true,
            true,
            [],
        ))->calculateNegation();

        $result_clauses = Algebra::groupImpossibilities([$clause1, $clause2]);

        $this->assertCount(0, $result_clauses);
    }

    /**
     * @param array<string, non-empty-list<Assertion>> $assertions_by_var
     * @psalm-pure
     */
    private static function clause(array $assertions_by_var, int $object_id = 1): Clause
    {
        return new Clause(
            array_map(
                static function (array $assertions): array {
                    $keyed = [];
                    foreach ($assertions as $assertion) {
                        $keyed[(string) $assertion] = $assertion;
                    }

                    return $keyed;
                },
                $assertions_by_var,
            ),
            1,
            $object_id,
        );
    }

    /**
     * @param list<Clause> $clauses
     */
    private function assertClausesAreKeyedByAssertionString(array $clauses): void
    {
        foreach ($clauses as $clause) {
            foreach ($clause->possibilities as $assertions) {
                foreach ($assertions as $assertion) {
                    // looked up by string: PHP turns the numeric id of a literal int into an int key
                    $this->assertSame($assertion, $assertions[(string) $assertion] ?? null);
                }
            }
        }
    }

    /**
     * @param list<Clause> $clauses
     * @return list<string>
     * @psalm-pure
     */
    private static function clauseStrings(array $clauses): array
    {
        return array_map(static fn(Clause $clause): string => (string) $clause, $clauses);
    }

    public function testGroupImpossibilitiesDropsContradictionOfLiteralInt(): void
    {
        $is_five = self::clause(['$a' => [new IsType(new TLiteralInt(5))]])->calculateNegation();
        $is_not_five = self::clause(['$a' => [new IsNotType(new TLiteralInt(5))]])->calculateNegation();

        $this->assertSame([], Algebra::groupImpossibilities([$is_not_five, $is_five]));
    }

    public function testNegateFormulaOfOredLiteralsDropsSubsumedGroupedClauses(): void
    {
        // !in_array($name, ['a', ..., 'l'], true) || !$k
        $formula = [];
        foreach (range('a', 'l') as $literal) {
            $formula[] = self::clause([
                '$name' => [new IsNotIdentical(TLiteralString::make($literal))],
                '$k' => [new Falsy()],
            ]);
        }

        $grouped = Algebra::groupImpossibilities(
            array_map(static fn(Clause $clause): Clause => $clause->calculateNegation(), $formula),
        );

        $this->assertSame(
            [
                '$k',
                implode(' || ', array_map(
                    static fn(string $literal): string => '($name is string(' . $literal . '))',
                    range('l', 'a'),
                )),
            ],
            self::clauseStrings($grouped),
        );

        $this->assertSame(
            [
                '$k',
                implode(' || ', array_map(
                    static fn(string $literal): string => '($name is string(' . $literal . '))',
                    range('l', 'a'),
                )),
            ],
            self::clauseStrings(Algebra::negateFormula($formula)),
        );
    }

    public function testGroupImpossibilitiesExpandsClauseWithTheSameImpossibilityOfAnotherVariable(): void
    {
        $grouped = Algebra::groupImpossibilities([
            self::clause([
                '$a' => [new IsNotIdentical(new TLiteralInt(5))],
                '$c' => [new Falsy()],
            ])->calculateNegation(),
            self::clause(['$b' => [new IsNotIdentical(new TLiteralInt(5))]])->calculateNegation(),
        ]);

        $this->assertSame(
            ['($a is int(5)) || ($b is int(5))', '($b is int(5)) || ($c)'],
            self::clauseStrings($grouped),
        );
    }

    public function testFilterClausesKeepsClauseAlreadyImpliedByLiteralIntType(): void
    {
        $clauses = Context::filterClauses(
            '$a',
            [self::clause(['$a' => [new IsType(new TLiteralInt(5))]])],
            new Type\Union([new TLiteralInt(5)]),
        );

        $this->assertSame(['$a is 5'], self::clauseStrings($clauses));
    }

    /**
     * @param array<string, non-empty-list<Assertion>> $this_assertions
     * @param array<string, non-empty-list<Assertion>> $other_assertions
     */
    #[DataProvider('providerContains')]
    public function testContains(array $this_assertions, array $other_assertions, bool $expected): void
    {
        $this->assertSame(
            $expected,
            self::clause($this_assertions)->contains(self::clause($other_assertions)),
        );
    }

    /**
     * @return iterable<string, array{array<string, non-empty-list<Assertion>>, array<string, non-empty-list<Assertion>>, bool}>
     * @psalm-pure
     */
    public static function providerContains(): iterable
    {
        yield 'same truthy' => [
            ['$a' => [new Truthy()]],
            ['$a' => [new Truthy()]],
            true,
        ];

        yield 'truthy does not contain falsy' => [
            ['$a' => [new Truthy()]],
            ['$a' => [new Falsy()]],
            false,
        ];

        yield 'falsy does not contain truthy' => [
            ['$a' => [new Falsy()]],
            ['$a' => [new Truthy()]],
            false,
        ];

        yield 'truthy or falsy contains truthy' => [
            ['$a' => [new Truthy(), new Falsy()]],
            ['$a' => [new Truthy()]],
            true,
        ];

        yield 'truthy does not contain truthy or falsy' => [
            ['$a' => [new Truthy()]],
            ['$a' => [new Truthy(), new Falsy()]],
            false,
        ];

        yield 'equal but distinct assertion objects' => [
            ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
            ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
            true,
        ];

        yield 'same assertion kind, other type' => [
            ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
            ['$a' => [new IsNotIdentical(new TLiteralInt(2))]],
            false,
        ];

        yield 'same type, negated assertion kind' => [
            ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
            ['$a' => [new IsIdentical(new TLiteralInt(1))]],
            false,
        ];

        yield 'superset of mixed assertions' => [
            ['$a' => [new IsType(new TInt()), new IsNotIdentical(new TLiteralInt(1)), new IsIsset()]],
            ['$a' => [new IsIsset(), new IsType(new TInt())]],
            true,
        ];

        yield 'one assertion missing' => [
            ['$a' => [new IsType(new TInt()), new IsIsset()]],
            ['$a' => [new IsType(new TInt()), new IsNotIdentical(new TLiteralInt(1))]],
            false,
        ];

        yield 'literal int assertions, keyed by the numeric id' => [
            ['$a' => [new IsType(new TLiteralInt(0)), new IsType(new TLiteralInt(5))]],
            ['$a' => [new IsType(new TLiteralInt(5))]],
            true,
        ];

        yield 'literal int assertion, other value' => [
            ['$a' => [new IsType(new TLiteralInt(0))]],
            ['$a' => [new IsType(new TLiteralInt(5))]],
            false,
        ];

        yield 'same assertion, other variable' => [
            ['$a' => [new Truthy()]],
            ['$b' => [new Truthy()]],
            false,
        ];

        yield 'all variables must be contained' => [
            ['$a' => [new Truthy()], '$b' => [new IsType(new TInt())]],
            ['$a' => [new Truthy()], '$b' => [new IsType(new TString())]],
            false,
        ];
    }

    /**
     * @param list<array<string, non-empty-list<Assertion>>> $formula
     * @param list<string> $expected
     */
    #[DataProvider('providerNegateFormula')]
    public function testNegateFormulaKeepsKeysCanonical(array $formula, array $expected): void
    {
        $negated_formula = Algebra::negateFormula(
            array_map(static fn(array $assertions): Clause => self::clause($assertions), $formula),
        );

        $this->assertClausesAreKeyedByAssertionString($negated_formula);
        $this->assertSame($expected, self::clauseStrings($negated_formula));
    }

    /**
     * @return iterable<string, array{list<array<string, non-empty-list<Assertion>>>, list<string>}>
     * @psalm-pure
     */
    public static function providerNegateFormula(): iterable
    {
        yield 'truthy' => [
            [['$a' => [new Truthy()]]],
            ['!$a'],
        ];

        yield 'falsy' => [
            [['$a' => [new Falsy()]]],
            ['$a'],
        ];

        yield 'identical' => [
            [['$a' => [new IsIdentical(new TLiteralInt(1))]]],
            ['$a is not int(1)'],
        ];

        yield 'not identical' => [
            [['$a' => [new IsNotIdentical(new TLiteralInt(1))]]],
            ['$a is int(1)'],
        ];

        yield 'literal int' => [
            [['$a' => [new IsType(new TLiteralInt(0))]]],
            ['$a is not 0'],
        ];

        yield 'orred assertions of several kinds' => [
            [['$a' => [new IsType(new TInt()), new IsNotIdentical(new TLiteralInt(1))]]],
            ['$a is not int', '$a is int(1)'],
        ];
    }

    /**
     * @param list<array<string, non-empty-list<Assertion>>> $formula
     * @param list<string> $expected
     */
    #[DataProvider('providerSimplifyCNF')]
    public function testSimplifyCNF(array $formula, array $expected): void
    {
        $clauses = [];

        foreach ($formula as $i => $assertions) {
            $clauses[] = self::clause($assertions, $i + 1);
        }

        $simplified_formula = Algebra::simplifyCNF($clauses);

        $this->assertClausesAreKeyedByAssertionString($simplified_formula);
        $this->assertSame($expected, self::clauseStrings($simplified_formula));
    }

    public function testSimplifyCNFRemovesTheNegationOfALongLiteralString(): void
    {
        // the id of the literal is cut short, but not the key of its assertion
        $type = new TLiteralString(str_repeat('a', 100));

        $simplified_formula = Algebra::simplifyCNF([
            self::clause(['$a' => [new IsType($type)]], 1),
            self::clause(['$a' => [(new IsType($type))->getNegation(), new IsType(new TInt())]], 2),
        ]);

        $this->assertSame(['$a is ' . $type->getId(), '$a is int'], self::clauseStrings($simplified_formula));

        $simplified_formula = Algebra::simplifyCNF([
            self::clause(['$a' => [new IsIdentical($type)]], 1),
            self::clause(['$a' => [new IsNotIdentical($type), new IsType(new TInt())]], 2),
        ]);

        $this->assertSame(['$a is ' . $type->getAssertionString(), '$a is int'], self::clauseStrings($simplified_formula));
    }

    /**
     * @return iterable<string, array{list<array<string, non-empty-list<Assertion>>>, list<string>}>
     * @psalm-pure
     */
    public static function providerSimplifyCNF(): iterable
    {
        yield 'truthy removes its falsy disjunct' => [
            [
                ['$a' => [new Truthy()]],
                ['$a' => [new Falsy(), new IsType(new TInt())], '$b' => [new IsIsset()]],
            ],
            ['$a', '($a is int) || ($b is isset)'],
        ];

        yield 'falsy removes its truthy disjunct' => [
            [
                ['$a' => [new Falsy()]],
                ['$a' => [new Truthy(), new IsType(new TInt())], '$b' => [new IsIsset()]],
            ],
            ['!$a', '($a is int) || ($b is isset)'],
        ];

        yield 'type removes its negation' => [
            [
                ['$a' => [new IsType(new TInt())]],
                ['$a' => [(new IsType(new TInt()))->getNegation()], '$b' => [new IsIsset()]],
            ],
            ['$a is int', '$b is isset'],
        ];

        yield 'null removes what null is not' => [
            [
                ['$a' => [new IsType(new TNull())]],
                [
                    '$a' => [
                        new Truthy(),
                        new NonEmpty(),
                        new IsIsset(),
                        new IsEqualIsset(),
                        new IsType(new TInt()),
                        new IsType(new TNamedObject('Foo')),
                        new IsIdentical(new TLiteralInt(1)),
                    ],
                    '$b' => [new Truthy()],
                ],
            ],
            ['$a is null', '$b'],
        ];

        yield 'null keeps what null may be' => [
            [
                ['$a' => [new IsType(new TNull())]],
                ['$a' => [new Falsy(), new IsNotType(new TInt())], '$b' => [new Truthy()]],
            ],
            ['$a is null', '((!$a) || ($a is not int)) || ($b)'],
        ];

        yield 'null keeps not being of an unknown type' => [
            [
                ['$a' => [new IsType(new TNull())]],
                ['$a' => [new IsNotType(new TNull(), '#1')], '$b' => [new Truthy()]],
            ],
            ['$a is null', '($a is not null) || ($b)'],
        ];

        yield 'not set removes what null is not' => [
            [
                ['$a' => [new IsNotIsset()]],
                ['$a' => [new Truthy(), new IsNotType(new TNull())], '$b' => [new Truthy()]],
            ],
            ['$a is not isset', '$b'],
        ];

        foreach ([new Truthy(), new NonEmpty(), new IsIsset(), new IsEqualIsset()] as $assertion) {
            yield (string) $assertion . ' removes null and not set' => [
                [
                    ['$a' => [$assertion]],
                    ['$a' => [new IsType(new TNull()), new IsNotIsset()], '$b' => [new Falsy()]],
                ],
                [self::clauseStrings([self::clause(['$a' => [$assertion]], 1)])[0], '!$b'],
            ];
        }

        yield 'falsy keeps null' => [
            [
                ['$a' => [new Falsy()]],
                ['$a' => [new IsType(new TNull())], '$b' => [new Truthy()]],
            ],
            ['!$a', '($a is null) || ($b)'],
        ];

        yield 'identical removes its negation' => [
            [
                ['$a' => [new IsIdentical(new TLiteralInt(1))]],
                ['$a' => [new IsNotIdentical(new TLiteralInt(1)), new IsType(new TString())]],
            ],
            ['$a is int(1)', '$a is string'],
        ];

        yield 'not identical removes its negation' => [
            [
                ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
                ['$a' => [new IsIdentical(new TLiteralInt(1)), new IsType(new TString())]],
            ],
            ['$a is not int(1)', '$a is string'],
        ];

        yield 'not type removes its negation' => [
            [
                ['$a' => [new IsNotType(new TInt())]],
                ['$a' => [new IsType(new TInt()), new IsType(new TString())]],
            ],
            ['$a is not int', '$a is string'],
        ];

        yield 'identical to an operand removes its negation' => [
            [
                ['$a' => [new IsIdentical(new TString(), '$b')]],
                ['$a' => [new IsNotIdentical(new TString(), '$b'), new IsType(new TInt())]],
            ],
            ['$a is string', '$a is int'],
        ];

        yield 'not identical to an operand removes its negation' => [
            [
                ['$a' => [new IsNotIdentical(new TString(), '$b')]],
                ['$a' => [new IsIdentical(new TString(), '$b'), new IsType(new TInt())]],
            ],
            ['$a is not string', '$a is int'],
        ];

        yield 'identical to another operand is not a negation' => [
            [
                ['$a' => [new IsIdentical(new TString(), '$b')]],
                ['$a' => [new IsNotIdentical(new TString(), '$c'), new IsType(new TNumericString())]],
            ],
            ['$a is string', '($a is not string) || ($a is numeric-string)'],
        ];

        yield 'single clause' => [
            [
                ['$a' => [new IsType(new TInt())], '$b' => [new Truthy()]],
            ],
            ['($a is int) || ($b)'],
        ];

        yield 'not identical to another value is not a negation' => [
            [
                ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
                ['$a' => [new IsIdentical(new TLiteralInt(2))]],
            ],
            ['$a is not int(1)', '$a is int(2)'],
        ];

        yield 'literal int removes its negation' => [
            [
                ['$a' => [new IsType(new TLiteralInt(0))]],
                ['$a' => [(new IsType(new TLiteralInt(0)))->getNegation(), new IsType(new TString())]],
            ],
            ['$a is 0', '$a is string'],
        ];

        yield 'contradiction is kept for the reconciler' => [
            [
                ['$a' => [new Truthy()]],
                ['$a' => [new Falsy()]],
            ],
            ['$a', '!$a'],
        ];

        yield 'clause containing another one is redundant' => [
            [
                ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
                ['$a' => [new IsNotIdentical(new TLiteralInt(1)), new Truthy()], '$b' => [new IsIsset()]],
            ],
            ['$a is not int(1)'],
        ];

        yield 'clause containing another one by its last variable is redundant' => [
            [
                ['$b' => [new IsIsset()]],
                ['$a' => [new IsType(new TInt())], '$b' => [new IsIsset()]],
            ],
            ['$b is isset'],
        ];

        yield 'clause containing another one by its last assertion of a variable is redundant' => [
            [
                ['$a' => [new IsType(new TString())]],
                ['$a' => [new IsType(new TInt()), new IsType(new TString())]],
            ],
            ['$a is string'],
        ];

        yield 'resolvent between clauses on one variable is redundant' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$c' => [new Truthy()]],
                ['$a' => [new Falsy()], '$d' => [new Truthy()]],
                ['$e' => [new IsNotIdentical(new TLiteralInt(1))]],
                ['$b' => [new Truthy()], '$d' => [new Truthy()]],
                ['$e' => [new IsNotIdentical(new TLiteralInt(2))]],
            ],
            ['($a) || ($b)', '$c', '(!$a) || ($d)', '$e is not int(1)', '$e is not int(2)'],
        ];

        yield 'resolvent of clauses that clash on one variable is redundant' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Falsy()], '$c' => [new Truthy()]],
                ['$b' => [new Truthy()], '$c' => [new Truthy()]],
            ],
            ['($a) || ($b)', '(!$a) || ($c)'],
        ];

        yield 'resolvents of a clause with clauses that clash on each of its variables are redundant' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$b' => [new Falsy()], '$c' => [new Truthy()]],
                ['$a' => [new Falsy()], '$d' => [new Truthy()]],
                ['$a' => [new Truthy()], '$c' => [new Truthy()]],
                ['$b' => [new Truthy()], '$d' => [new Truthy()]],
            ],
            ['($a) || ($b)', '(!$b) || ($c)', '(!$a) || ($d)'],
        ];

        yield 'resolvent of clauses that clash on two variables is no tautology to remove' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Falsy()], '$b' => [new Falsy()]],
                ['$c' => [new Truthy()], '$d' => [new Truthy()]],
            ],
            ['($a) || ($b)', '(!$a) || (!$b)', '($c) || ($d)'],
        ];

        yield 'resolution needs a single assertion on the clashing variable' => [
            [
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Truthy()]],
                ['$a' => [(new IsType(new TInt()))->getNegation()], '$c' => [new Truthy()]],
                ['$b' => [new Truthy()], '$c' => [new Truthy()]],
            ],
            [
                '(($a is int) || ($a is string)) || ($b)',
                '($a is not int) || ($c)',
                '($b) || ($c)',
            ],
        ];

        yield 'resolution needs a single assertion on the clashing variable of the second clause' => [
            [
                ['$a' => [(new IsType(new TInt()))->getNegation()], '$c' => [new Truthy()]],
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Truthy()]],
                ['$b' => [new Truthy()], '$c' => [new Truthy()]],
            ],
            [
                '($a is not int) || ($c)',
                '(($a is int) || ($a is string)) || ($b)',
                '($b) || ($c)',
            ],
        ];

        yield 'clauses on the same variables that clash on one of them drop it' => [
            [
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Truthy()]],
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Falsy()]],
            ],
            ['($a is int) || ($a is string)'],
        ];

        yield 'clauses on the same variables with one assertion that clash on one of them drop it' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Truthy()], '$b' => [new Falsy()]],
            ],
            ['$a'],
        ];

        yield 'contradiction with what is left of two clauses is kept for the reconciler' => [
            [
                ['$a' => [(new IsType(new TInt()))->getNegation()], '$c' => [(new IsType(new TInt()))->getNegation()]],
                ['$a' => [new IsType(new TInt())], '$c' => [(new IsType(new TInt()))->getNegation()]],
                ['$c' => [new IsType(new TInt())]],
            ],
            ['$c is int', '$c is not int', '$a is int'],
        ];

        yield 'clause that dropped a variable is compared again as a clause on the other ones' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()], '$c' => [new Truthy()]],
                ['$a' => [new Falsy()], '$b' => [new Truthy()], '$c' => [new Truthy()]],
                ['$b' => [new Falsy()], '$c' => [new Truthy()]],
            ],
            ['$c'],
        ];

        yield 'clause left with one variable removes its negation in turn' => [
            [
                ['$b' => [new Falsy()], '$c' => [new Truthy()]],
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Falsy()]],
            ],
            ['!$a', '$b', '$c'],
        ];

        yield 'clause that dropped a variable removes the negation of the other one' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Truthy()], '$b' => [new Falsy()]],
                ['$a' => [new Falsy()], '$c' => [new Truthy()]],
            ],
            ['$a', '$c'],
        ];

        yield 'values remove those that none of them is' => [
            [
                ['$a' => [new IsIdentical(new TLiteralInt(1)), new IsIdentical(new TLiteralInt(2))]],
                [
                    '$a' => [
                        new IsIdentical(new TLiteralInt(2)),
                        new IsIdentical(new TLiteralInt(3)),
                        new IsType(new TString()),
                    ],
                    '$b' => [new Truthy()],
                ],
            ],
            ['($a is int(1)) || ($a is int(2))', '($a is int(2)) || ($b)'],
        ];

        yield 'clause that dropped its first variable is compared again by the next one' => [
            [
                ['$a' => [(new IsType(new TString()))->getNegation()], '$b' => [(new IsType(new TInt()))->getNegation()]],
                ['$a' => [new IsType(new TString())], '$b' => [(new IsType(new TInt()))->getNegation()]],
                ['$a' => [new IsType(new TInt())]],
            ],
            ['$a is int', '$b is not int'],
        ];

        yield 'clauses on the same variables with other assertions on one of them are kept' => [
            [
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Truthy()]],
                ['$a' => [new IsType(new TInt()), new IsType(new TFloat())], '$b' => [new Falsy()]],
            ],
            [
                '(($a is int) || ($a is string)) || ($b)',
                '(($a is int) || ($a is float)) || (!$b)',
            ],
        ];

        yield 'clauses on the same variables with more assertions on one of them are kept' => [
            [
                ['$a' => [new IsType(new TInt())], '$b' => [new Truthy()]],
                ['$a' => [new IsType(new TInt()), new IsType(new TString())], '$b' => [new Falsy()]],
            ],
            ['($a is int) || ($b)', '(($a is int) || ($a is string)) || (!$b)'],
        ];

        yield 'clauses clashing on their first variable only are kept' => [
            [
                ['$a' => [new Truthy()], '$b' => [new Truthy()]],
                ['$a' => [new Falsy()], '$c' => [new Truthy()]],
            ],
            ['($a) || ($b)', '(!$a) || ($c)'],
        ];

        yield 'chain of values a variable is not' => [
            [
                ['$a' => [new IsNotIdentical(new TLiteralInt(1))]],
                ['$a' => [new IsNotIdentical(new TLiteralInt(2))]],
                ['$a' => [new IsNotIdentical(new TLiteralInt(3))]],
                ['$a' => [new IsIdentical(new TLiteralInt(2)), new IsIdentical(new TLiteralInt(4))]],
            ],
            ['$a is not int(1)', '$a is not int(2)', '$a is not int(3)', '$a is int(4)'],
        ];
    }

    public function testCombineOredClausesKeepsNumericKeys(): void
    {
        $clauses = Algebra::combineOredClauses(
            [self::clause(['$a' => [new IsType(new TLiteralInt(5))]], 1)],
            [self::clause(['$a' => [new IsType(new TLiteralInt(7)), new IsType(new TLiteralInt(5))]], 2)],
            3,
        );

        $this->assertClausesAreKeyedByAssertionString($clauses);
        $this->assertSame(['($a is 5) || ($a is 7)'], self::clauseStrings($clauses));
        $this->assertTrue($clauses[0]->contains(self::clause(['$a' => [new IsType(new TLiteralInt(7))]])));
    }

    public function testCombineOredClausesGivesUpOnMorePairsThanSimplifyCnfHandles(): void
    {
        $clauses = Algebra::combineOredClauses(
            self::clausesOfVars('$a', 100),
            self::clausesOfVars('$b', intdiv(Algebra::MAX_COMBINATIONS, 100) + 1),
            3,
        );

        $this->assertCount(1, $clauses);
        $this->assertTrue($clauses[0]->wedge);
    }

    public function testCombineOredClausesCombinesAsManyPairsAsSimplifyCnfHandles(): void
    {
        $clauses = Algebra::combineOredClauses(
            self::clausesOfVars('$a', 100),
            self::clausesOfVars('$b', intdiv(Algebra::MAX_COMBINATIONS, 100)),
            3,
        );

        $this->assertCount(Algebra::MAX_COMBINATIONS, $clauses);
        $this->assertFalse($clauses[0]->wedge);
    }

    /**
     * @return list<Clause>
     * @psalm-pure
     */
    private static function clausesOfVars(string $prefix, int $count): array
    {
        return array_map(
            static fn(int $i): Clause => self::clause([$prefix . $i => [new IsType(new TInt())]]),
            range(1, $count),
        );
    }

    #[DataProvider('providerBoundsOredTogether')]
    public function testCombineOredClausesDropsBoundsThatCoverEveryNumber(
        Assertion $left,
        Assertion $right,
        bool $covers_every_number,
    ): void {
        $clauses = Algebra::combineOredClauses(
            [self::clause(['$a' => [$left]], 1)],
            [self::clause(['$a' => [$right], '$b' => [new IsType(new TInt())]], 2)],
            3,
        );

        $this->assertCount($covers_every_number ? 0 : 1, $clauses);
    }

    /**
     * @return iterable<string, array{Assertion, Assertion, bool}>
     * @psalm-pure
     */
    public static function providerBoundsOredTogether(): iterable
    {
        yield 'overlapping' => [new IsGreaterThanOrEqualTo(10), new IsLessThanOrEqualTo(40), true];
        yield 'overlapping, strict' => [new IsGreaterThan(0), new IsLessThan(21), true];
        yield 'meeting, one inclusive' => [new IsGreaterThan(20), new IsLessThanOrEqualTo(20), true];
        yield 'meeting, both inclusive' => [new IsGreaterThanOrEqualTo(20), new IsLessThanOrEqualTo(20), true];
        yield 'meeting, both strict' => [new IsGreaterThan(20), new IsLessThan(20), false];
        yield 'next to each other' => [new IsGreaterThanOrEqualTo(21), new IsLessThanOrEqualTo(20), false];
        yield 'apart' => [new IsLessThan(10), new IsGreaterThan(20), false];
        yield 'both lower' => [new IsGreaterThan(10), new IsGreaterThanOrEqualTo(40), false];
        yield 'null is less than 3' => [new IsGreaterThanOrEqualTo(-5), new IsLessThan(3), true];
        yield 'null is neither greater than -1 nor less than 0' => [new IsGreaterThan(-1), new IsLessThan(0), false];
        yield 'null is neither at least -1 nor less than 0' => [
            new IsGreaterThanOrEqualTo(-1),
            new IsLessThan(0),
            false,
        ];
        yield 'true is neither greater than 19 nor less than 21' => [new IsGreaterThan(19), new IsLessThan(21), false];
        yield 'true is neither greater than -5 nor at most 0' => [new IsGreaterThan(-5), new IsLessThanOrEqualTo(0), false];
    }

    public function testFormulaOfOredRangesHasOneClausePerGap(): void
    {
        $stmt = StatementsProvider::parseStatements(
            '<?php $x >= 50 && $x <= 60 || $x >= 10 && $x <= 20 || $x >= 30 && $x <= 40;',
            7_04_00,
        )[0];

        $this->assertInstanceOf(PhpParser\Node\Stmt\Expression::class, $stmt);

        $file_analyzer = new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');
        $file_analyzer->context = new Context();
        $statements_analyzer = new StatementsAnalyzer($file_analyzer, new NodeDataProvider(), false);

        $clauses = FormulaGenerator::getFormula(
            spl_object_id($stmt->expr),
            spl_object_id($stmt->expr),
            $stmt->expr,
            null,
            $statements_analyzer,
        );

        $this->assertSame(
            [
                '($x is not <50) || ($x is not <10) || ($x is not <30)',
                '($x is not <50) || ($x is not >20) || ($x is not <30)',
                '($x is not <50) || ($x is not >20) || ($x is not >40)',
                '($x is not >60) || ($x is not >20) || ($x is not >40)',
            ],
            self::clauseStrings($clauses),
        );
    }

    public function testFormulaOfUnknownExpressionIsKeyedByAssertionString(): void
    {
        $stmt = StatementsProvider::parseStatements(
            '<?php unknown_function($a) && (unknown_function($b) || $c !== 1);',
            7_04_00,
        )[0];

        $this->assertInstanceOf(PhpParser\Node\Stmt\Expression::class, $stmt);

        $file_analyzer = new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');
        $file_analyzer->context = new Context();
        $statements_analyzer = new StatementsAnalyzer($file_analyzer, new NodeDataProvider(), false);

        $clauses = FormulaGenerator::getFormula(
            spl_object_id($stmt->expr),
            spl_object_id($stmt->expr),
            $stmt->expr,
            null,
            $statements_analyzer,
        );

        $this->assertNotSame([], $clauses);
        $this->assertClausesAreKeyedByAssertionString($clauses);

        $negated_clauses = Algebra::negateFormula($clauses);

        $this->assertClausesAreKeyedByAssertionString($negated_clauses);
        $this->assertClausesAreKeyedByAssertionString(Algebra::simplifyCNF([...$clauses, ...$negated_clauses]));
    }
}

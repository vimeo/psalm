<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Perf;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Perf\Collector;
use Psalm\Tests\TestCase;

use function array_keys;
use function str_repeat;

final class WorkCountTest extends TestCase
{
    public function testAnalysisCountsEachKindOfWork(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param list<int|string> $a */
                function f(array $a): int {
                    $n = 0;
                    foreach ($a as $v) {
                        if (is_int($v)) {
                            $n += $v;
                        }
                    }

                    return $n;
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
        $this->assertSame(
            [
                'context.clones',
                'expressions',
                'function_like.passes',
                'loop.body_passes',
                'reconciler.reconciliations',
                'statements',
                'type.union_combinations',
            ],
            array_keys($result['work']),
        );
        $this->assertSame(1, $result['work']['function_like.passes']);
    }
    public function testTheFirstPassOverTheBodyOfADoWhileIsALoopPass(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(int $i): int {
                    do {
                        $i++;
                    } while ($i < 10);

                    return $i;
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
        $this->assertSame(2, $result['work']['loop.body_passes']);
    }

    /**
     * @return iterable<string, array{string, int}>
     * @psalm-pure
     */
    public static function providerConditions(): iterable
    {
        yield 'or' => ['ok(1) || ok(2)', 2];
        yield 'orOfFive' => ['ok(1) || ok(2) || ok(3) || ok(4) || ok(5)', 5];
        yield 'and' => ['ok(1) && ok(2)', 2];
        yield 'andOfFive' => ['ok(1) && ok(2) && ok(3) && ok(4) && ok(5)', 5];
        yield 'orInAnd' => ['(ok(1) || ok(2)) && ok(3)', 3];
        yield 'andInOr' => ['ok(1) && ok(2) || ok(3) && ok(4)', 4];
    }

    #[DataProvider('providerConditions')]
    public function testEachOperandOfAConditionIsAnalysedOnce(string $condition, int $operands): void
    {
        // each operand after the first one adds a call, its argument and an operator
        $this->assertSame(
            3 * ($operands - 1),
            $this->countExpressionsOfIf($condition, 'operands.php') - $this->countExpressionsOfIf('ok(1)', 'one.php'),
        );
    }

    private function countExpressionsOfIf(string $condition, string $file_name): int
    {
        $this->addFile(
            $file_name,
            '<?php
                function ok(int $_i): bool { return (bool) rand(0, 1); }
                if (' . $condition . ') {
                }',
        );

        Collector::start(null, []);

        try {
            $this->analyzeFile($file_name, new Context());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);

        return $result['work']['expressions'];
    }

    public function testSwitchDoesNotCombineAgainTheVariablesItsCasesLeaveAlone(): void
    {
        // the first two analyses also load what the next ones reuse
        $this->countCombinationsOfSwitch(1);
        $this->countCombinationsOfSwitch(2);

        $combinations_of_10 = $this->countCombinationsOfSwitch(10);
        $combinations_of_20 = $this->countCombinationsOfSwitch(20);
        $combinations_of_30 = $this->countCombinationsOfSwitch(30);

        // $n cases and $n variables: one more variable adds as many combinations whatever the number of cases
        $this->assertSame(
            $combinations_of_20 - $combinations_of_10,
            $combinations_of_30 - $combinations_of_20,
        );
    }

    /**
     * The unions combined for a switch of $n cases, each assigning a variable of its own
     */
    private function countCombinationsOfSwitch(int $n): int
    {
        $assignments = '';
        $cases = '';

        for ($i = 0; $i < $n; $i++) {
            $assignments .= '$v' . $i . ' = null;' . "\n";
            $cases .= 'case "k' . $i . '": $v' . $i . ' = $s; break;' . "\n";
        }

        $file_name = 'switch' . $n . '.php';

        $this->addFile(
            $file_name,
            '<?php
                function f' . $n . '(string $s): void {
                    ' . $assignments . '
                    switch ($s) {
                        ' . $cases . '
                    }
                }',
        );

        return $this->countCombinations($file_name);
    }

    public function testWriteUnderAKeyDoesNotCombineTheOtherKeysOfDisjointShapes(): void
    {
        // the first two analyses also load what the next ones reuse
        $this->countCombinationsOfWrites(1, 1);
        $this->countCombinationsOfWrites(2, 2);

        // one more write combines as many types whatever the number of keys it leaves alone
        $this->assertSame(
            $this->countCombinationsOfWrites(5, 2) - $this->countCombinationsOfWrites(5, 1),
            $this->countCombinationsOfWrites(10, 2) - $this->countCombinationsOfWrites(10, 1),
        );
    }

    /**
     * The unions combined for $writes nested writes into an array of disjoint shapes, which also have $keys other keys
     */
    private function countCombinationsOfWrites(int $keys, int $writes): int
    {
        $items = '';

        for ($i = 0; $i < $keys; $i++) {
            $items .= '"k' . $i . '" => "", ';
        }

        $file_name = 'writes' . $keys . '_' . $writes . '.php';

        $this->addFile(
            $file_name,
            '<?php
                function w' . $keys . '_' . $writes . '(string $s, bool $b): array {
                    $a = $b
                        ? ["x" => 1, "y" => 1, "written" => ["n" => ""], ' . $items . ']
                        : ["x" => 2, "y" => 2, "written" => ["n" => ""], ' . $items . '];
                    ' . str_repeat('$a["written"]["n"] .= $s;' . "\n", $writes) . '
                    return $a;
                }',
        );

        return $this->countCombinations($file_name);
    }

    private function countCombinations(string $file_name): int
    {
        Collector::start(null, []);

        try {
            $this->analyzeFile($file_name, new Context());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);

        return $result['work']['type.union_combinations'];
    }
}

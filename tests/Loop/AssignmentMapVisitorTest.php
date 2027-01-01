<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpParser\ParserFactory;
use Psalm\Internal\PhpVisitor\AssignmentMapVisitor;

use function array_keys;
use function sort;

final class AssignmentMapVisitorTest extends TestCase
{
    /**
     * @param list<string> $expected_feeding
     */
    #[DataProvider('providerLoopBodies')]
    public function testFeedingVarIds(string $body, array $expected_feeding): void
    {
        $stmts = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php ' . $body);
        self::assertNotNull($stmts);

        $visitor = AssignmentMapVisitor::collect($stmts, null, collects_feeding_var_ids: true);

        $feeding = array_keys($visitor->getFeedingVarIds());
        sort($feeding);

        self::assertSame($expected_feeding, $feeding);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerLoopBodies(): iterable
    {
        yield 'propertyReadBeforeItsWriteFeeds' => ['$p->a = $p->b; $p->b = 1;', ['$p->b']];
        yield 'propertyReadAfterItsWriteDoesNotFeed' => ['$p->b = 1; $p->a = $p->b;', []];
        yield 'staticPropertyReadAfterItsWriteDoesNotFeed' => ['P::$b = 1; P::$a = P::$b;', []];
        yield 'nestedPropertyReadAfterItsWriteDoesNotFeed' => ['$p->q->b = 1; $p->a = $p->q->b;', []];
        yield 'propertyWrittenInABranchFeeds' => ['if (f()) { $p->b = 1; } $p->a = $p->b;', ['$p->b']];
        yield 'propertyOfAReassignedObjectFeeds' => ['$p->b = 1; $p = f(); $p->a = $p->b;', ['$p', '$p->b']];
        yield 'propertyOfAnIntermediateReassignedObjectFeeds'
            => ['$p->q->b = 1; $p->q = f(); $p->a = $p->q->b;', ['$p->q', '$p->q->b']];
        yield 'propertyOfAnObjectReassignedInTheReadingExpressionFeeds'
            => ['$p->b = 1; $x = [$p = f(), $p->b];', ['$p', '$p->b']];
        yield 'propertyOfAnObjectReassignedByTheConditionReadingItFeeds'
            => ['$p->b = 1; $a[($p = f()) ? ($p->b ? 1 : 2) : 0]++;', ['$a', '$p', '$p->b']];
        yield 'propertyOfAForeachValueFeeds'
            => ['$p->b = 1; foreach (f() as $p) { $p->a = $p->b; }', ['$p', '$p->b']];
        yield 'propertyOfAnObjectPassedToACallFeeds' => ['$p->b = 1; f($p); $p->a = $p->b;', ['$p', '$p->b']];
        yield 'propertyWrittenThroughAnOffsetFeeds' => ['$p[0]->b = 1; $p->a = $p[1]->b;', ['$p->b']];
        yield 'variableReadByAConditionBeforeItsWriteFeeds'
            => ['if ($a === 1) {} elseif ($b === 1) {} switch ($c) {} $a = 1; $b = 1; $c = 1;', ['$a', '$b', '$c']];
        yield 'variableReadByAConditionAfterItsWriteDoesNotFeed' => ['$a = 1; if ($a === 1) {}', []];
        yield 'variableReadByATernaryOrAMatchBeforeItsWriteFeeds'
            => ['echo $a ? 1 : 2; echo match ($b) { 1, $c => 2, default => 3 }; $a = $b = $c = 1;', ['$a', '$b', '$c']];
        yield 'variableReadByALogicalOperatorBeforeItsWriteFeeds' => ['$a && f(); f() or $b; $a = $b = 1;', ['$a', '$b']];
        yield 'variableReadByACaseBeforeItsWriteFeeds'
            => ['switch (true) { case $a === 1: break; case $b: break; } $a = $b = 1;', ['$a', '$b']];
        yield 'variableReadByANestedLoopBeforeItsWriteFeeds'
            => ['while ($a) {} for (; $b;) {} do {} while ($c); $a = 1; $b = 1; $c = 1;', ['$a', '$b', '$c']];
        yield 'variableReadByAStatementBeforeItsWriteFeeds'
            => ['if (f()) { return $a; } echo $b; f($c); $a = $b = $c = 1;', ['$a', '$b', '$c']];
        yield 'variableOnlyWrittenDoesNotFeed' => ['$a = 1; $b[] = 1; $c .= "s"; [$d, $e[0]] = f(); $i++;', []];
        yield 'arrayOfAnItemChangedByAnOperatorFeeds' => ['$a[$k] .= "s"; $b[$k]++; --$c[$k]; $d[$k][0] += 1;', ['$a', '$b', '$c', '$d']];
        yield 'variableNestedInItselfDoesNotFeed'
            => ['$a = f() ? ["a" => $a] : [[$a["b"] ?? null]]; $b[1] = [$b[1] ?? $b];'
                . '$c = match (f()) { 1 => [$c], default => [1] + [$c] };', []];
        yield 'variableReadToComputeItselfFeeds' => ['$a = $a ? 1 : 2; $b = f($b); [$c] = [$c];', ['$a', '$b', '$c']];
        yield 'variableWhoseOldValueIsUsedFeeds'
            => ['$x = $a++; $x = $b ??= 1; f($c .= "s"); $x = ($d = $d ?? 1); $a = $b = $c = $d = 1;', ['$a', '$b', '$c', '$d']];
        yield 'variableNamedInCompactFeeds' => ['$x = compact("a"); $a = 1;', ['$a']];
        yield 'variableWrittenInALoopLeftByABreakFeeds' => ['if (f()) { break; } $a = 1;', ['$a']];
        yield 'variableWrittenBeforeTheBreakDoesNotFeed' => ['$a = 1; if (f()) { break; } $b = 1; break;', ['$b']];
        yield 'breakOfANestedLoopOrSwitchDoesNotLeaveTheLoop'
            => ['while (f()) { break; } switch (f()) { case 1: break; default: continue 2; } $a = 1;', []];
        yield 'variableWrittenInALoopLeftByAJumpOfANestedOneFeeds'
            => ['while (f()) { break 2; } $a = 1;', ['$a']];
        yield 'variableWrittenInALoopContinuingTheOneAroundItFeeds'
            => ['if (f()) { continue 2; } $a = 1;', ['$a']];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Analyzer;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentReanalysisCounter;
use Psalm\Internal\Perf\Collector;
use stdClass;

use function array_column;

final class ArgumentReanalysisCounterTest extends TestCase
{
    private int $now_ns = 1_000_000_000;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Collector::setClock(fn(): int => $this->now_ns);
    }

    #[Override]
    protected function tearDown(): void
    {
        ArgumentReanalysisCounter::reset();
        Collector::reset();
        Collector::setClock(null);
        parent::tearDown();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function advance(int $milliseconds): void
    {
        $this->now_ns += $milliseconds * 1_000_000;
    }

    public function testArgumentsAnalysedAgainInTheSameContextAndLoopPassAreCounted(): void
    {
        Collector::start(null, []);
        $analysis = Collector::fileStart('/proj/src/A.php', 'src/A.php');

        $context = new stdClass();
        $closure = new stdClass();
        $inner = new stdClass();

        // first type of the receiver
        ArgumentReanalysisCounter::start($closure, $context, 0, true);
        ArgumentReanalysisCounter::start($inner, $context, 0, false);
        ArgumentReanalysisCounter::end();
        $this->advance(30);
        ArgumentReanalysisCounter::end();

        // second type: both are analysed again, the nested one inside the closure's repeated analysis
        ArgumentReanalysisCounter::start($closure, $context, 0, true);
        $this->advance(10);
        ArgumentReanalysisCounter::start($inner, $context, 0, false);
        $this->advance(5);
        ArgumentReanalysisCounter::end();
        ArgumentReanalysisCounter::end();

        // the next pass of a loop analyses the closure again in the same context
        ArgumentReanalysisCounter::start($closure, $context, 1, true);
        $this->advance(30);
        ArgumentReanalysisCounter::end();

        // a new context
        ArgumentReanalysisCounter::start($closure, new stdClass(), 1, true);
        $this->advance(30);
        ArgumentReanalysisCounter::end();

        Collector::analysisEnd('/proj/src/A.php', 'src/A.php', $analysis, 0);
        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [
                'measure.args.analyzed' => 6,
                'measure.args.repeated' => 2,
                'measure.args.repeated_closures' => 1,
                'measure.args.repeated_ms' => 15,
            ],
            array_column($result['caps'], 'count', 'name'),
        );
    }

    public function testTheTimeOfRepeatedAnalysesAddsUpToWholeMilliseconds(): void
    {
        Collector::start(null, []);

        $context = new stdClass();
        $node = new stdClass();

        ArgumentReanalysisCounter::start($node, $context, 0, false);
        ArgumentReanalysisCounter::end();

        for ($i = 0; $i < 3; $i++) {
            ArgumentReanalysisCounter::start($node, $context, 0, false);
            $this->now_ns += 600_000;
            ArgumentReanalysisCounter::end();
        }

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(1, array_column($result['caps'], 'count', 'name')['measure.args.repeated_ms']);
    }
}

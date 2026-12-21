<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Perf;

use Psalm\Context;
use Psalm\Internal\Perf\Collector;
use Psalm\Tests\TestCase;

use function array_keys;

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
        $this->assertSame(3, $result['work']['loop.body_passes']);
    }
}

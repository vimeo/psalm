<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

use function gc_collect_cycles;
use function gc_disable;

/**
 * Psalm's own CLI runs with the cycle collector off. Its runs inside an analysis walk the big live heap of the codebase
 * again and again, so the garbage of the tests is collected only when every tenth one finishes.
 *
 * @psalm-api phpunit.xml.dist registers it
 */
final class CollectCyclesExtension implements Extension
{
    #[Override]
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        gc_disable();
        $facade->registerSubscriber(new class implements FinishedSubscriber {
            private int $finished_tests = 0;

            #[Override]
            public function notify(Finished $event): void
            {
                $this->finished_tests++;

                if ($this->finished_tests % 10 === 0) {
                    gc_collect_cycles();
                }
            }
        });
    }
}

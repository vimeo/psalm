<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Parallel\Context\Context;
use Amp\Parallel\Context\ContextException;
use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Fork\SignalDiagnosticContext;

final class SignalDiagnosticContextTest extends TestCase
{
    public function testCloseSuppressesSignalContextExceptionAndMarksClosed(): void
    {
        $inner = $this->createStub(Context::class);
        $inner->method('close')->willThrowException(new ContextException('Worker exited due to signal 9', 9));

        $context = new SignalDiagnosticContext($inner);
        $context->close();

        $this->assertTrue($context->isClosed());
    }

    public function testPoolKillClosesRemainingWorkersWhenOneDiedFromSignal(): void
    {
        $first = $this->createStub(Context::class);
        $first->method('close')->willThrowException(new ContextException('Worker exited due to signal 9', 9));

        $second = $this->createMock(Context::class);
        $second->expects($this->once())->method('close');

        $factory = $this->createStub(ContextFactory::class);
        $factory->method('start')->willReturnOnConsecutiveCalls(
            new SignalDiagnosticContext($first),
            new SignalDiagnosticContext($second),
        );

        $pool = new ContextWorkerPool(2, new ContextWorkerFactory(contextFactory: $factory));
        $w1 = $pool->getWorker();
        $w2 = $pool->getWorker();
        unset($w1, $w2);

        $pool->kill();
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\EventDispatcher;
use Psalm\Plugin\EventHandler\AddCallTaintsInterface;
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeExistenceCheckInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\AfterEveryFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterMethodCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\ClassFilePathProviderInterface;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Plugin\EventHandler\StringInterpreterInterface;
use Psalm\Tests\TestCase;

final class EventDispatcherTest extends TestCase
{
    /**
     * @return iterable<int, array{class-string, bool}> whether a scan may call the handler
     * @psalm-pure
     */
    public static function providerHandlers(): iterable
    {
        yield [AfterMethodCallAnalysisInterface::class, false];
        yield [AfterFunctionCallAnalysisInterface::class, false];
        yield [AfterEveryFunctionCallAnalysisInterface::class, false];
        yield [BeforeExpressionAnalysisInterface::class, false];
        yield [AfterExpressionAnalysisInterface::class, false];
        yield [BeforeStatementAnalysisInterface::class, false];
        yield [AfterStatementAnalysisInterface::class, false];
        yield [StringInterpreterInterface::class, true];
        yield [AfterClassLikeExistenceCheckInterface::class, false];
        yield [AfterClassLikeAnalysisInterface::class, false];
        yield [AfterClassLikeVisitInterface::class, true];
        yield [AfterCodebasePopulatedInterface::class, false];
        yield [BeforeAddIssueInterface::class, true];
        yield [AfterAnalysisInterface::class, false];
        yield [AfterFileAnalysisInterface::class, false];
        yield [BeforeFileAnalysisInterface::class, false];
        yield [AfterFunctionLikeAnalysisInterface::class, false];
        yield [AddTaintsInterface::class, false];
        yield [RemoveTaintsInterface::class, false];
        yield [AddCallTaintsInterface::class, false];
        yield [RemoveCallTaintsInterface::class, false];
        yield [ClassFilePathProviderInterface::class, true];
    }

    /**
     * @param class-string $interface
     */
    #[DataProvider('providerHandlers')]
    public function testHasScanHandlers(string $interface, bool $expected): void
    {
        $dispatcher = new EventDispatcher();
        self::assertFalse($dispatcher->hasScanHandlers());

        $dispatcher->registerClass($this->createStub($interface)::class);
        self::assertSame($expected, $dispatcher->hasScanHandlers());
    }
}

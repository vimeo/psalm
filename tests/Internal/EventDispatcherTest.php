<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Override;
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

use function dirname;
use function strtolower;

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

    public function testHasCallTaintsHandlers(): void
    {
        foreach ([AddCallTaintsInterface::class, RemoveCallTaintsInterface::class] as $interface) {
            $dispatcher = new EventDispatcher();
            $dispatcher->registerClass($this->createStub(AddTaintsInterface::class)::class);
            self::assertFalse($dispatcher->hasCallTaintsHandlers());

            $dispatcher->registerClass($this->createStub($interface)::class);
            self::assertTrue($dispatcher->hasCallTaintsHandlers());
        }
    }

    public function testTheFirstExistingPathGivenForAClassIsUsed(): void
    {
        $class = 'Acme\GivenByAPlugin';
        $file_path = dirname(__DIR__) . '/fixtures/ClassGivenByAPlugin/given.php';
        $config = $this->testConfig;
        $config->eventDispatcher->registerClass((new class implements ClassFilePathProviderInterface {
            /** @psalm-pure */
            #[Override]
            public static function getClassFilePath(string $class): ?string
            {
                return null;
            }
        })::class);
        $config->eventDispatcher->registerClass((new class implements ClassFilePathProviderInterface {
            /** @psalm-pure */
            #[Override]
            public static function getClassFilePath(string $class): ?string
            {
                return __DIR__ . '/missing.php';
            }
        })::class);
        self::assertSame([], $config->findFilesForMissingClassLikes([$class]));

        $config->eventDispatcher->registerClass((new class implements ClassFilePathProviderInterface {
            /** @psalm-pure */
            #[Override]
            public static function getClassFilePath(string $class): ?string
            {
                return dirname(__DIR__) . '/fixtures/ClassGivenByAPlugin/given.php';
            }
        })::class);
        $config->eventDispatcher->registerClass((new class implements ClassFilePathProviderInterface {
            /** @psalm-pure */
            #[Override]
            public static function getClassFilePath(string $class): ?string
            {
                return __FILE__;
            }
        })::class);
        self::assertSame([$file_path], $config->findFilesForMissingClassLikes([$class]));

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->queueClassLikeForScanning($class);
        $codebase->scanFiles();
        self::assertTrue($codebase->classlike_storage_provider->has(strtolower($class)));
    }
}

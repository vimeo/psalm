<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\Scanner;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;

use const PHP_EOL;

/**
 * @internal
 * @psalm-import-type ThreadData from Scanner
 * @psalm-import-type ClassLikesThreadData from ClassLikes
 * @implements Task<null, void, void>
 */
final class InitScannerTask implements Task
{
    /**
     * The global functions, constants, unresolved and deprecated constants the worker inherited when it was forked.
     * The parent process has them already and keeps its own when merging (see Functions::addGlobalFunctions(),
     * Codebase::addGlobalConstantTypes(), Codebase::addUnresolvedGlobalConstants() and
     * Codebase::addDeprecatedGlobalConstants()), so the worker reports only the ones it added: ShutdownScannerTask
     * would otherwise send every stub back once per worker.
     *
     * @var array{
     *     functions: array<string, true>,
     *     constants: array<string, true>,
     *     unresolved_constants: array<string, true>,
     *     deprecated_constants: array<string, true>,
     * }
     */
    private static array $inherited = [
        'functions' => [],
        'constants' => [],
        'unresolved_constants' => [],
        'deprecated_constants' => [],
    ];

    /**
     * What the scanner and the classlikes held when the worker was forked: the parent has it already
     *
     * @var ThreadData
     */
    private static array $scanner_data = [[], [], [], [], [], [], [], [], [], [], []];

    /**
     * @var ClassLikesThreadData
     */
    private static array $classlikes_data = [[], [], [], [], []];

    #[Override]
    final public function run(Channel $channel, Cancellation $cancellation): mixed
    {
        Perf\Collector::workerStart('scan');
        $analyzer = ProjectAnalyzer::getInstance();
        $analyzer->progress->debug('Initialising forked process for scanning' . PHP_EOL);

        $codebase = $analyzer->getCodebase();
        $statements_provider = $codebase->statements_provider;

        $codebase->scanner->isForked();
        self::$inherited = [
            'functions' => array_fill_keys(array_keys($codebase->functions->getAllStubbedFunctions()), true),
            'constants' => array_fill_keys(array_keys($codebase->getAllStubbedConstants()), true),
            'unresolved_constants' => array_fill_keys(array_keys($codebase->getAllUnresolvedGlobalConstants()), true),
            'deprecated_constants' => $codebase->getAllDeprecatedGlobalConstants(),
        ];
        self::$scanner_data = $codebase->scanner->getThreadData();
        self::$classlikes_data = $codebase->classlikes->getThreadData();
        FileStorageProvider::deleteAll();
        ClassLikeStorageProvider::deleteAll();

        $statements_provider->resetDiffs();

        $analyzer->progress->debug('Have initialised forked process for scanning' . PHP_EOL);

        return null;
    }

    /**
     * @template TKey of string
     * @template T
     * @param array<TKey, T> $all
     * @param 'functions'|'constants'|'unresolved_constants'|'deprecated_constants' $kind
     * @return array<TKey, T>
     */
    public static function withoutInherited(string $kind, array $all): array
    {
        return array_diff_key($all, self::$inherited[$kind]);
    }

    /**
     * @return ThreadData
     */
    public static function scannerDataSinceFork(Scanner $scanner): array
    {
        return $scanner->getThreadDataSince(self::$scanner_data);
    }

    /**
     * @return ClassLikesThreadData
     */
    public static function classLikesDataSinceFork(ClassLikes $classlikes): array
    {
        return $classlikes->getThreadDataSince(self::$classlikes_data);
    }
}

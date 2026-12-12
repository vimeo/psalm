<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PhpParser\Node\Stmt;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

use function basename;

/**
 * Reads the statements of a file at the end of the analysis of each other file, as the analysis of a child class reads
 * those of its parent
 */
final class StatementsReader implements AfterFileAnalysisInterface
{
    public static string $file_path = '';

    /** @var array<string, Stmt> the first statement read, by the name of the file whose analysis read it */
    public static array $reads = [];

    #[Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        $file_path = $event->getStatementsSource()->getFilePath();
        if (self::$file_path === '' || $file_path === self::$file_path) {
            return;
        }

        self::$reads[basename($file_path)] = $event->getCodebase()->getStatementsForFile(self::$file_path)[0];
    }
}

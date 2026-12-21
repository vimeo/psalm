<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\Stmt\ClassLike;
use Psalm\Codebase;
use Psalm\FileManipulation;
use Psalm\FileSource;
use Psalm\Storage\ClassLikeStorage;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class AfterClassLikeVisitEvent
{
    /**
     * @param FileManipulation[] $file_replacements
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClassLike $stmt,
        private readonly ClassLikeStorage $storage,
        private readonly FileSource $statements_source,
        private readonly Codebase $codebase,
        private array $file_replacements = [],
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public function getStmt(): ClassLike
    {
        return $this->stmt;
    }

    /**
     * @psalm-mutation-free
     */
    public function getStorage(): ClassLikeStorage
    {
        return $this->storage;
    }

    /**
     * @psalm-mutation-free
     */
    public function getStatementsSource(): FileSource
    {
        return $this->statements_source;
    }

    /**
     * @psalm-mutation-free
     */
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * @return FileManipulation[]
     * @psalm-mutation-free
     */
    public function getFileReplacements(): array
    {
        return $this->file_replacements;
    }

    /**
     * Psalm ignores these replacements, as it doesn't scan every file on each run: make them in another hook, like
     * AfterClassLikeAnalysisInterface
     *
     * @param FileManipulation[] $file_replacements
     * @psalm-external-mutation-free
     */
    public function setFileReplacements(array $file_replacements): void
    {
        $this->file_replacements = $file_replacements;
    }
}

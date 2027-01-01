<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\Stmt;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\StatementsSource;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class BeforeStatementAnalysisEvent
{
    /**
     * @param list<FileManipulation> $file_replacements
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private Stmt $stmt,
        private readonly Context $context,
        private readonly StatementsSource $statements_source,
        private readonly Codebase $codebase,
        private array $file_replacements = [],
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public function getStmt(): Stmt
    {
        return $this->stmt;
    }

    /**
     * Only the next event handlers see this statement: Psalm analyses the original one
     *
     * @psalm-external-mutation-free
     */
    public function setStmt(Stmt $stmt): void
    {
        $this->stmt = $stmt;
    }

    /**
     * @psalm-mutation-free
     */
    public function getContext(): Context
    {
        return $this->context;
    }

    /**
     * @psalm-mutation-free
     */
    public function getStatementsSource(): StatementsSource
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
     * @return list<FileManipulation>
     * @psalm-mutation-free
     */
    public function getFileReplacements(): array
    {
        return $this->file_replacements;
    }

    /**
     * @param list<FileManipulation> $file_replacements
     * @psalm-external-mutation-free
     */
    public function setFileReplacements(array $file_replacements): void
    {
        $this->file_replacements = $file_replacements;
    }
}

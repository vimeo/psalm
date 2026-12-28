<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\Stmt;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\StatementsSource;
use Psalm\Storage\FileStorage;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class BeforeFileAnalysisEvent
{
    private bool $declarations_cli_only = false;

    /**
     * @param list<Stmt> $stmts
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly StatementsSource $statements_source,
        private readonly Context $file_context,
        private readonly FileStorage $file_storage,
        private readonly Codebase $codebase,
        private readonly array $stmts,
        private bool $cli_only = false,
    ) {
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
    public function getFileContext(): Context
    {
        return $this->file_context;
    }

    /**
     * @psalm-mutation-free
     */
    public function getFileStorage(): FileStorage
    {
        return $this->file_storage;
    }

    /**
     * @psalm-mutation-free
     */
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * @return list<Stmt>
     * @psalm-mutation-free
     */
    public function getStmts(): array
    {
        return $this->stmts;
    }

    /**
     * Whether the top-level code of the file, and the closures in it, only run from the command line: a plugin marked
     * the file, or it is included from such code
     *
     * @psalm-mutation-free
     */
    public function isFileCliOnly(): bool
    {
        return $this->cli_only;
    }

    /**
     * Says that the top-level code of the file, and the closures in it, only run from the command line (e.g. a
     * framework's migrations), like code marked `@psalm-cli-only`. The functions and classes it declares are not: see
     * markDeclarationsAsCliOnly().
     *
     * @psalm-external-mutation-free
     */
    public function markFileAsCliOnly(): void
    {
        $this->cli_only = true;
    }

    /**
     * Whether the functions and classes the file declares only exist in command-line processes: a plugin marked them
     *
     * @psalm-mutation-free
     */
    public function areDeclarationsCliOnly(): bool
    {
        return $this->declarations_cli_only;
    }

    /**
     * Says that only command-line processes load the functions and classes the file declares (e.g. those of a test
     * suite), so their code only runs from the command line, whatever it overrides. Unlike `@psalm-cli-only`, it
     * doesn't make Psalm report the code calling them. It says nothing about the top-level code of the file: see
     * markFileAsCliOnly().
     *
     * @psalm-external-mutation-free
     */
    public function markDeclarationsAsCliOnly(): void
    {
        $this->declarations_cli_only = true;
    }
}

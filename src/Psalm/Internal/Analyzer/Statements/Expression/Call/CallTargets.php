<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use Psalm\Internal\Analyzer\StatementsAnalyzer;

/**
 * A call analysed once for each of its targets: each type of its receiver, each part of an intersection or type of a
 * template's bound, each class a class-string names, each method a string names. The type coverage counts each
 * argument where a target first analyses it, and gives each argument one verdict for its checks against the
 * parameters of all the targets: mixed if one of them is. A by-reference argument counts where a target first writes
 * it back.
 *
 * @internal
 */
final class CallTargets
{
    /** Returns whether the caller must close the frame in its finally block. */
    public static function start(StatementsAnalyzer $statements_analyzer, CallLike $call): bool
    {
        return $statements_analyzer->getCodebase()->analyzer->startCallTargets($call);
    }

    public static function stop(StatementsAnalyzer $statements_analyzer, bool $started): void
    {
        if ($started) {
            $statements_analyzer->getCodebase()->analyzer->stopCallTargets();
        }
    }

    /**
     * The analysis of the next target of the call starts, if it has an open frame
     */
    public static function next(StatementsAnalyzer $statements_analyzer, CallLike $call): void
    {
        $statements_analyzer->getCodebase()->analyzer->nextCallTarget($call);
    }

    /**
     * Whether an earlier target of the call wrote the by-reference argument back already: its writeback counted. If
     * none did, the current target is the first one.
     */
    public static function writesBackAgain(StatementsAnalyzer $statements_analyzer, Expr $arg_value): bool
    {
        return $statements_analyzer->getCodebase()->analyzer->writesArgumentBackAgain($arg_value);
    }
}

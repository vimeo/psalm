<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\Class_;
use PhpToken;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;

use function strlen;
use function substr;

use const T_IMPLEMENTS;

/**
 * @internal
 */
final class ArgumentMapPopulator
{
    /**
     * Records the code of each argument, from the parenthesis or comma before it to the one after it
     *
     * @param MethodCall|StaticCall|FuncCall|New_ $stmt
     */
    public static function recordArgumentPositions(
        StatementsAnalyzer $statements_analyzer,
        Expr $stmt,
        Codebase $codebase,
        string $function_reference,
    ): void {
        $callee = $stmt instanceof New_ ? $stmt->class : $stmt->name;

        if ($callee instanceof Class_) {
            // the arguments of an anonymous class are inside its node, after its attributes
            $position = $callee->getStartFilePos() - 1;
            foreach ($callee->attrGroups as $attr_group) {
                $position = $attr_group->getEndFilePos();
            }
        } else {
            $position = $callee->getEndFilePos();
        }
        ++$position;

        // a call made up by Psalm, whose name isn't in the file
        if ($position <= $stmt->getStartFilePos()) {
            return;
        }

        $file_path = $statements_analyzer->getFilePath();
        $file_contents = $codebase->file_provider->getContents($file_path);
        $call_end = $stmt->getEndFilePos() + 1;
        $argument_start = null;
        $argument_number = 0;

        // only the code around the arguments is tokenized, theirs can have commas and parentheses
        foreach ([...$stmt->getArgs(), null] as $next_argument) {
            $gap_end = $next_argument?->getStartFilePos() ?? $call_end;

            // a call made up by Psalm, whose arguments aren't written in it, after its name
            if ($gap_end < $position || $gap_end > $call_end) {
                return;
            }

            $gap = substr($file_contents, $position, $gap_end - $position);

            foreach (PhpToken::tokenize('<?php ' . $gap) as $token) {
                $token_start = $position + $token->pos - strlen('<?php ');

                if ($argument_start === null) {
                    // the comma is that of `call_user_func('foo', $argument)`, recorded as a call of `foo`
                    if ($token->is(['(', ','])) {
                        $argument_start = $token_start + 1;
                    } elseif ($token->is([T_IMPLEMENTS, '{'])) {
                        // an anonymous class without arguments
                        return;
                    }
                } elseif ($token->is([',', ')'])) {
                    $codebase->analyzer->addNodeArgument(
                        $file_path,
                        $argument_start,
                        $token_start,
                        $function_reference,
                        $argument_number,
                    );

                    if ($token->text === ')') {
                        return;
                    }

                    ++$argument_number;
                    $argument_start = $token_start + 1;
                }
            }

            if ($next_argument !== null) {
                $position = $next_argument->getEndFilePos() + 1;
            }
        }
    }
}

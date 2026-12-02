<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PhpToken;
use Psalm\Internal\PhpVisitor\RepairedOffsetVisitor;
use Throwable;

use function array_slice;
use function count;
use function strlen;
use function strrpos;
use function strspn;
use function substr;

use const T_ATTRIBUTE;
use const T_CLOSE_TAG;
use const T_CURLY_OPEN;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_FOR;
use const T_INLINE_HTML;

/**
 * Parses code whose brackets were left open while it's being written, e.g. `foo($a->` in a function body, as if they
 * were closed, so that the parser keeps the code around them.
 *
 * @internal
 */
final class BracketRepairer
{
    /**
     * The errors are those of the code as written, the statements those of the code with its open brackets closed, when
     * the parser recovers more of it.
     *
     * @return list<Stmt>
     */
    public static function parse(Parser $parser, string $code, Collecting $error_handler): array
    {
        $errors_before = count($error_handler->getErrors());

        try {
            /** @var list<Stmt> */
            $stmts = $parser->parse($code, $error_handler) ?? [];
        } catch (Throwable) {
            return [];
        }

        $error_count = count($error_handler->getErrors()) - $errors_before;

        if ($error_count === 0 || !($repair = self::repair($code))) {
            return $stmts;
        }

        [$repaired_code, $insertions] = $repair;
        $repaired_error_handler = new Collecting();

        try {
            /** @var list<Stmt> */
            $repaired_stmts = $parser->parse($repaired_code, $repaired_error_handler) ?? [];
        } catch (Throwable) {
            return $stmts;
        }

        if (count($repaired_error_handler->getErrors()) > $error_count) {
            return $stmts;
        }

        /** @var list<Stmt> */
        return (new NodeTraverser(new RepairedOffsetVisitor($insertions)))->traverse($repaired_stmts);
    }

    /**
     * @return array{string, non-empty-list<array{int, int}>}|null the repaired code, and the offset and length of each
     *     insertion, in the original code's offsets
     */
    private static function repair(string $code): ?array
    {
        /**
         * @var list<array{string, bool, int}> the closer each open bracket expects, whether it opens the head of a
         *     `for`, and the indentation of its line
         */
        $stack = [];
        $insertions = [];
        $repaired = '';
        $copied_up_to = 0;
        $last_end = 0;
        $previous = null;

        foreach (PhpToken::tokenize($code) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            $text = $token->text;
            $missing = '';
            $newline = $token->pos > 0 ? strrpos($code, "\n", $token->pos - strlen($code) - 1) : false;
            $line_start = $newline === false ? 0 : $newline + 1;
            $indentation = strspn($code, " \t", $line_start);

            if ($text === '(' || $text === '[' || $token->id === T_ATTRIBUTE) {
                $stack[] = [$text === '(' ? ')' : ']', $text === '(' && $previous?->id === T_FOR, $indentation];
            } elseif ($text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $stack[] = ['}', false, $indentation];
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $i = count($stack) - 1;

                // a closer starting its line closes the bracket opened on a line indented as much
                if ($token->pos === $line_start + $indentation) {
                    for (; $i >= 0 && $stack[$i][2] > $indentation; $i--);

                    if ($i < 0 || $stack[$i][0] !== $text || $stack[$i][2] !== $indentation) {
                        $i = count($stack) - 1;
                    }
                }

                for (; $i >= 0 && $stack[$i][0] !== $text; $i--);

                // a closer nothing opened is left to the parser
                if ($i >= 0) {
                    $missing = self::close($stack, $i + 1);
                    $stack = array_slice($stack, 0, $i);
                }
            } elseif ($text === ';' || $token->id === T_CLOSE_TAG) {
                // a statement can't end inside parentheses or square brackets, except in the head of a `for`
                for ($i = count($stack); $i > 0 && $stack[$i - 1][0] !== '}' && !$stack[$i - 1][1]; $i--);

                $missing = self::close($stack, $i);
                $stack = array_slice($stack, 0, $i);
            }

            if ($missing !== '') {
                // after inline HTML, the closers go where PHP code resumes
                $at = $previous?->is([T_INLINE_HTML, T_CLOSE_TAG]) ? $token->pos : $last_end;
                $repaired .= substr($code, $copied_up_to, $at - $copied_up_to) . $missing;
                $copied_up_to = $at;
                $insertions[] = [$at, strlen($missing)];
            }

            $previous = $token;
            $last_end = $token->pos + strlen($text);
        }

        if ($stack) {
            $missing = self::close($stack, 0);
            $repaired .= substr($code, $copied_up_to) . $missing;
            $insertions[] = [strlen($code), strlen($missing)];

            return [$repaired, $insertions];
        }

        if (!$insertions) {
            return null;
        }

        return [$repaired . substr($code, $copied_up_to), $insertions];
    }

    /**
     * The closers of the brackets open from the given depth up, innermost first
     *
     * @param list<array{string, bool, int}> $stack
     * @psalm-pure
     */
    private static function close(array $stack, int $from): string
    {
        $closers = '';

        for ($i = count($stack) - 1; $i >= $from; $i--) {
            $closers .= $stack[$i][0];
        }

        return $closers;
    }
}

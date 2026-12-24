<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Parser;

use function count;
use function preg_replace;
use function preg_split;
use function str_repeat;
use function strlen;
use function substr;
use function substr_count;
use function token_get_all;

/**
 * Given a list of file diffs, this scans an AST to find the sections it can replace, and parses
 * just those methods.
 *
 * @internal
 */
final class PartialParserVisitor extends PhpParser\NodeVisitorAbstract
{
    private const FAKE_CLASS_START = '<?php class _ {';

    private bool $must_rescan = false;

    private int $non_method_changes;

    /**
     * @param non-empty-list<array{int, int, int, int, int}> $offset_map
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Parser $parser,
        private readonly Collecting $error_handler,
        private readonly array $offset_map,
        private readonly string $b_file_contents,
    ) {
        $this->non_method_changes = count($offset_map);
    }

    /** @return int|list<PhpParser\Node>|null */
    #[Override]
    public function enterNode(PhpParser\Node $node): int|array|null
    {
        /** @var array{startFilePos: int, endFilePos: int, startLine: int} */
        $attrs = $node->getAttributes();

        $cs = $node->getComments();
        $stmt_start_pos = $cs !== [] ? $cs[0]->getStartFilePos() : $attrs['startFilePos'];
        $stmt_end_pos = $attrs['endFilePos'];

        if ($this->offset_map[0][0] > $stmt_end_pos) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        $start_offset = 0;
        $end_offset = 0;
        $line_offset = 0;
        $changes_in_method = 0;

        foreach ($this->offset_map as [$a_s, $a_e, , $b_e, $line_diff]) {
            if ($a_s > $stmt_end_pos) {
                break;
            }

            $end_offset = $b_e - $a_e;

            if ($a_e < $stmt_start_pos) {
                $start_offset = $end_offset;
                $line_offset = $line_diff;
            } elseif ($node instanceof PhpParser\Node\Stmt\ClassMethod
                && $a_s >= $stmt_start_pos
                && $a_e <= $stmt_end_pos
            ) {
                ++$changes_in_method;
            } elseif (!$node instanceof PhpParser\Node\Stmt\Namespace_
                && !$node instanceof PhpParser\Node\Stmt\ClassLike
            ) {
                return $this->rescan();
            }
        }

        if ($changes_in_method > 0) {
            $this->non_method_changes -= $changes_in_method;

            return $this->parseMethod($stmt_start_pos + $start_offset, $stmt_end_pos + $end_offset);
        }

        if ($cs !== []) {
            $node->setAttribute('comments', OffsetShifterVisitor::shiftComments(
                $cs,
                $line_offset,
                static fn(int $pos): int => $pos + $start_offset,
            ));
        }

        $node->setAttribute('startFilePos', $attrs['startFilePos'] + $start_offset);
        $node->setAttribute('endFilePos', $stmt_end_pos + $end_offset);
        $node->setAttribute('startLine', $attrs['startLine'] + $line_offset);

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function mustRescan(): bool
    {
        return $this->must_rescan || $this->non_method_changes;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function rescan(): int
    {
        $this->must_rescan = true;

        return self::STOP_TRAVERSAL;
    }

    /**
     * @return int|list<PhpParser\Node> the method in an array, so that the traverser doesn't enter it
     */
    private function parseMethod(int $start_pos, int $end_pos): int|array
    {
        // To avoid a parser error during completion we replace
        //
        // Foo::
        // if (...) {}
        //
        // with
        //
        // Foo::;
        // if (...) {}
        //
        // If anyone's unlucky enough to have a static method named "if" with a newline
        // before the method name e.g.
        //
        // Foo::
        // if(...);
        //
        // This transformation will break that.
        $parts = preg_split(
            '/(?<=->|::)(?=\r?\n\s*(?:if|list)\s*\()/',
            substr($this->b_file_contents, $start_pos, $end_pos - $start_pos + 1),
        );

        if ($parts === false) {
            return $this->rescan();
        }

        $fake_class = self::FAKE_CLASS_START;
        $semicolon_positions = [];

        foreach ($parts as $i => $part) {
            if ($i > 0) {
                $semicolon_positions[] = strlen($fake_class);
                $fake_class .= ';';
            }

            $fake_class .= $part;
        }

        $fake_class .= '}';

        $error_handler = new Collecting();
        $stmts = $this->parser->parse($fake_class, $error_handler) ?? [];

        if (!isset($stmts[0]) || !$stmts[0] instanceof PhpParser\Node\Stmt\ClassLike) {
            // changes "): {" to ") {"
            $hacky_class_fix = (string) preg_replace(
                '/(\)[\s]*):([\s]*\{)/',
                '$1 $2',
                self::balanceBrackets($fake_class),
            );

            if ($hacky_class_fix !== $fake_class) {
                $stmts = $this->parser->parse($hacky_class_fix, $error_handler) ?? [];
            }
        }

        // the edit can close the method and its class, and open others
        if (count($stmts) !== 1
            || !$stmts[0] instanceof PhpParser\Node\Stmt\ClassLike
            || count($stmts[0]->stmts) !== 1
        ) {
            return $this->rescan();
        }

        $lines_before = substr_count($this->b_file_contents, "\n", 0, $start_pos);
        $position_shifter = new OffsetShifterVisitor(
            $start_pos - strlen(self::FAKE_CLASS_START),
            $lines_before,
            $semicolon_positions,
            $end_pos,
        );

        foreach ($error_handler->getErrors() as $error) {
            if ($error->hasColumnInfo()) {
                /** @var array{startFilePos: int, endFilePos: int} */
                $error_attrs = $error->getAttributes();
                $error = new PhpParser\Error(
                    $error->getRawMessage(),
                    [
                        'startFilePos' => $position_shifter->shift($error_attrs['startFilePos']),
                        'endFilePos' => $position_shifter->shift($error_attrs['endFilePos']),
                        'startLine' => $error->getStartLine() + $lines_before,
                    ],
                );
            }

            $this->error_handler->handleError($error);
        }

        (new PhpParser\NodeTraverser($position_shifter))->traverse($stmts);

        return [$stmts[0]->stmts[0]];
    }

    /**
     * @psalm-pure
     */
    private static function balanceBrackets(string $fake_class): string
    {
        $tokens = token_get_all($fake_class);

        $brace_count = 0;

        foreach ($tokens as $token) {
            if ($token === '{') {
                ++$brace_count;
            } elseif ($token === '}') {
                --$brace_count;
            }
        }

        if ($brace_count > 0) {
            $fake_class .= str_repeat('}', $brace_count);
        }

        return $fake_class;
    }
}

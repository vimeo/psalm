<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;

/**
 * Moves the positions of an AST parsed from repaired code back to the original code
 *
 * @internal
 */
final class RepairedOffsetVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @param non-empty-list<array{int, int}> $insertions the offset and length of each insertion, in the original code
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly array $insertions,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($comments = $node->getComments()) {
            $new_comments = [];

            foreach ($comments as $c) {
                $class = $c instanceof PhpParser\Comment\Doc ? PhpParser\Comment\Doc::class : PhpParser\Comment::class;
                $new_comments[] = new $class(
                    $c->getText(),
                    $c->getStartLine(),
                    $this->toOriginal($c->getStartFilePos(), false),
                    $c->getStartTokenPos(),
                    $c->getEndLine(),
                    $this->toOriginal($c->getEndFilePos(), true),
                    $c->getEndTokenPos(),
                );
            }

            $node->setAttribute('comments', $new_comments);
        }

        $node->setAttribute('startFilePos', $this->toOriginal($node->getStartFilePos(), false));
        $node->setAttribute('endFilePos', $this->toOriginal($node->getEndFilePos(), true));

        return null;
    }

    /**
     * A position inside inserted code moves to the original code just after it for a start, just before it for an
     * (inclusive) end.
     *
     * @psalm-mutation-free
     */
    private function toOriginal(int $position, bool $is_end): int
    {
        if ($position < 0) {
            return $position;
        }

        $shift = 0;

        foreach ($this->insertions as [$offset, $length]) {
            if ($position < $offset + $shift) {
                break;
            }

            if ($position < $offset + $shift + $length) {
                return $is_end ? $offset - 1 : $offset;
            }

            $shift += $length;
        }

        return $position - $shift;
    }
}

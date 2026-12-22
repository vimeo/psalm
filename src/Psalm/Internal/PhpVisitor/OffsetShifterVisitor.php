<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Closure;
use Override;
use PhpParser;

/**
 * Shifts all nodes in a given AST by a set amount
 *
 * @internal
 */
final class OffsetShifterVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @param array<int, int> $extra_offsets
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly int $file_offset,
        private readonly int $line_offset,
        private array $extra_offsets,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        /** @var array{startFilePos: int, endFilePos: int, startLine: int} */
        $attrs = $node->getAttributes();

        if ($cs = $node->getComments()) {
            $node->setAttribute('comments', self::shiftComments(
                $cs,
                $this->line_offset,
                fn(int $pos): int => $pos + $this->file_offset + ($this->extra_offsets[$pos] ?? 0),
            ));
        }

        $node->setAttribute(
            'startFilePos',
            $attrs['startFilePos'] + $this->file_offset + ($this->extra_offsets[$attrs['startFilePos']] ?? 0),
        );
        $node->setAttribute(
            'endFilePos',
            $attrs['endFilePos'] + $this->file_offset + ($this->extra_offsets[$attrs['endFilePos']] ?? 0),
        );
        $node->setAttribute('startLine', $attrs['startLine'] + $this->line_offset);

        return null;
    }

    /**
     * @param array<PhpParser\Comment> $comments
     * @param Closure[_](int):int $shift_pos
     * @return list<PhpParser\Comment>
     * @psalm-pure
     */
    public static function shiftComments(array $comments, int $line_offset, Closure $shift_pos): array
    {
        $new_comments = [];

        foreach ($comments as $c) {
            $new_comments[] = $c instanceof PhpParser\Comment\Doc
                ? new PhpParser\Comment\Doc(
                    $c->getText(),
                    $c->getStartLine() + $line_offset,
                    $shift_pos($c->getStartFilePos()),
                )
                : new PhpParser\Comment(
                    $c->getText(),
                    $c->getStartLine() + $line_offset,
                    $shift_pos($c->getStartFilePos()),
                );
        }

        return $new_comments;
    }
}

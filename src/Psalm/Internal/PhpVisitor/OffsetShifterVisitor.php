<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Closure;
use Override;
use PhpParser;

use function min;

/**
 * Shifts all nodes in a given AST by a set amount
 *
 * @internal
 */
final class OffsetShifterVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @param list<int> $inserted_positions the positions of the characters that are not in the file, in order
     * @param int $last_pos the position in the file that no node goes past
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly int $file_offset,
        private readonly int $line_offset,
        private readonly array $inserted_positions,
        private readonly int $last_pos,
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
                $this->shift(...),
            ));
        }

        $node->setAttribute('startFilePos', $this->shift($attrs['startFilePos']));
        $node->setAttribute('endFilePos', $this->shift($attrs['endFilePos']));
        $node->setAttribute('startLine', $attrs['startLine'] + $this->line_offset);

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function shift(int $pos): int
    {
        $shifted_pos = $pos + $this->file_offset;

        foreach ($this->inserted_positions as $inserted_position) {
            if ($inserted_position > $pos) {
                break;
            }

            --$shifted_pos;
        }

        return min($shifted_pos, $this->last_pos);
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

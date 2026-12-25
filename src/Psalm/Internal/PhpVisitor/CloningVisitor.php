<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/**
 * Clones every node and its comments, so that changing the copy leaves the original untouched
 *
 * @internal
 */
final class CloningVisitor extends NodeVisitorAbstract
{
    #[Override]
    public function enterNode(Node $node): Node
    {
        $node = clone $node;

        if (($cs = $node->getComments()) !== []) {
            $comments = [];
            foreach ($cs as $i => $comment) {
                $comments[$i] = clone $comment;
            }

            $node->setAttribute('comments', $comments);
        }

        return $node;
    }
}

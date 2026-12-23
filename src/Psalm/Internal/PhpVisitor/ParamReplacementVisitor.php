<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use Psalm\FileManipulation;

use function preg_match_all;
use function strlen;

use const PREG_OFFSET_CAPTURE;

/**
 * @internal
 */
final class ParamReplacementVisitor extends PhpParser\NodeVisitorAbstract
{
    /** @var list<FileManipulation> */
    private array $replacements = [];

    private bool $new_name_replaced = false;

    private bool $new_new_name_used = false;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $old_name,
        private readonly string $new_name,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\Expr\Variable) {
            if ($node->name === $this->old_name) {
                $this->replacements[] = new FileManipulation(
                    (int) $node->getAttribute('startFilePos') + 1,
                    (int) $node->getAttribute('endFilePos') + 1,
                    $this->new_name,
                );
            } elseif ($node->name === $this->new_name) {
                if ($this->new_new_name_used) {
                    $this->replacements = [];
                    return self::STOP_TRAVERSAL;
                }

                $this->replacements[] = new FileManipulation(
                    (int) $node->getAttribute('startFilePos') + 1,
                    (int) $node->getAttribute('endFilePos') + 1,
                    $this->new_name . '_new',
                );

                $this->new_name_replaced = true;
            } elseif ($node->name === $this->new_name . '_new') {
                if ($this->new_name_replaced) {
                    $this->replacements = [];
                    return self::STOP_TRAVERSAL;
                }

                $this->new_new_name_used = true;
            }
        }

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof PhpParser\Comment\Doc) {
                $this->replaceInDocblock($comment);
            }
        }

        return null;
    }

    /**
     * Only the names change: another param of the method may be renamed in the same docblock
     */
    private function replaceInDocblock(PhpParser\Comment\Doc $docblock): void
    {
        $new_names = [
            $this->old_name => $this->new_name,
            $this->new_name => $this->new_name . '_new',
        ];

        // not the static property in `@see Foo::$name`
        preg_match_all(
            '/(?<!::)\$(' . $this->old_name . '|' . $this->new_name . ')(?![\w\x80-\xff])/',
            $docblock->getText(),
            $matches,
            PREG_OFFSET_CAPTURE,
        );

        foreach ($matches[1] as [$name, $offset]) {
            $start = $docblock->getStartFilePos() + $offset;
            $this->replacements[] = new FileManipulation($start, $start + strlen($name), $new_names[$name]);
        }
    }

    /**
     * @return list<FileManipulation>
     */
    public function getReplacements(): array
    {
        return $this->replacements;
    }
}

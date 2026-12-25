<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

use function preg_match_all;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * Collects the names that `use` statements can give a meaning to, in the statements of a file or of a namespace
 *
 * @internal
 */
final class WrittenNamesVisitor extends NodeVisitorAbstract
{
    /** @var array<lowercase-string, true> the names of one part of the classes, those declared or imported included */
    private array $class_names = [];

    /** @var array<lowercase-string, true> the classes declared in the statements */
    public array $declared_classes = [];

    /** @var array<lowercase-string, true> such as `Foo\Bar` */
    private array $qualified_names = [];

    /** @var array<string, true> the words of the docblocks: only their case tells a class from the text */
    private array $docblock_words = [];

    /** the name of a function or of a constant, which the `use` of a class does not change */
    private ?Name $ignored_name = null;

    /**
     * @param array<Stmt> $stmts
     */
    public static function collect(array $stmts): self
    {
        $visitor = new self();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor;
    }

    /** @psalm-mutation-free */
    public function hasName(string $name): bool
    {
        if (isset($this->class_names[strtolower($name)]) || isset($this->docblock_words[$name])) {
            return true;
        }

        return $this->getNamesUnder($name) !== [];
    }

    /**
     * What follows $prefix in the names it starts: `bar` for `Foo\Bar`
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getNamesUnder(string $prefix): array
    {
        $prefix = strtolower($prefix) . '\\';
        $names = [];

        foreach ($this->qualified_names as $name => $_) {
            if (str_starts_with($name, $prefix)) {
                $names[] = substr($name, strlen($prefix));
            }
        }

        return $names;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(Node $node): ?int
    {
        foreach ($node->getComments() as $comment) {
            if ($comment instanceof Doc) {
                $this->addDocblockNames($comment->getText());
            }
        }

        // a namespace has its own `use` statements
        if ($node instanceof Stmt\Namespace_) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                if (($node->type | $use->type) === Stmt\Use_::TYPE_NORMAL) {
                    $this->class_names[$use->getAlias()->toLowerString()] = true;
                }
            }

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Stmt\ClassLike && $node->name !== null) {
            $this->class_names[$node->name->toLowerString()] = true;
            $this->declared_classes[$node->name->toLowerString()] = true;
        } elseif (($node instanceof Expr\FuncCall || $node instanceof Expr\ConstFetch)
            && $node->name instanceof Name
            && $node->name->isUnqualified()
        ) {
            $this->ignored_name = $node->name;
        } elseif ($node instanceof Name && $node !== $this->ignored_name) {
            if ($node->isUnqualified()) {
                $this->class_names[$node->toLowerString()] = true;
            } elseif ($node->isQualified()) {
                $this->qualified_names[$node->toLowerString()] = true;
            }
        }

        return null;
    }

    /** @psalm-capabilities read-props|write-this-props|write-refs */
    private function addDocblockNames(string $docblock): void
    {
        // PHP allows the bytes of the non-ASCII characters in the names
        $part = '[\w\x80-\xff]';

        preg_match_all("/(?<!$part|[\\\\$]|::)(?!\d)$part+(?:\\\\$part+)*/", $docblock, $matches);

        foreach ($matches[0] ?? [] as $name) {
            if (str_contains($name, '\\')) {
                $this->qualified_names[strtolower($name)] = true;
            } else {
                $this->docblock_words[$name] = true;
            }
        }
    }
}

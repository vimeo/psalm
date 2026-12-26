<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use Closure;
use Override;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use Psalm\Node\Expr\PartialApplication;
use SplObjectStorage;

use function array_pop;
use function end;
use function is_string;

/**
 * Finds the places in the code whose types are reported, in source order
 *
 * @internal
 * @psalm-import-type Assignment from KeyPrinter
 */
final class TypeSiteVisitor extends NodeVisitorAbstract
{
    private string $namespace = '';

    /** @var list<string> the named class-likes and function-likes around the node */
    private array $symbols = [];

    /** @var array<int, string> the symbols of the anonymous classes by offset, numbered from the second equal one on */
    public array $anonymous_classes = [];

    /** @var array<string, int> */
    private array $anonymous_class_counts = [];

    /** @var SplObjectStorage<Node, true> the expressions that are written, unset or a part of another site, not read */
    private SplObjectStorage $not_read;

    /**
     * @param Closure(SiteKind, Node, string, ?Assignment): void $on_site gets the kind, the node, the symbol it is in
     *     and the assignment it is a target of
     * @param (Closure(Stmt\ClassLike): void)|null $on_class_like gets the class-likes instead of going into them, as
     *     their members have node data of their own
     * @psalm-capabilities read-props
     */
    public function __construct(private readonly Closure $on_site, private readonly ?Closure $on_class_like = null)
    {
        $this->not_read = new SplObjectStorage();
    }

    #[Override]
    public function enterNode(Node $node): ?int
    {
        // constant expressions, which are evaluated when the file is scanned
        if ($node instanceof Node\AttributeGroup
            || $node instanceof Stmt\ClassConst
            || $node instanceof Stmt\Const_
            || $node instanceof Stmt\EnumCase
            || $node instanceof Node\PropertyItem
        ) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($this->on_class_like !== null && self::hasOwnNodeData($node)) {
            if ($node instanceof Stmt\ClassLike) {
                ($this->on_class_like)($node);
            }

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Stmt\Namespace_) {
            $this->namespace = $node->name !== null ? $node->name->toString() . '\\' : '';
        }

        $symbol = $this->getSymbolOf($node);

        if ($symbol !== null) {
            $this->symbols[] = $symbol;
        }

        if ($node instanceof Stmt\ClassLike && $node->name === null && $symbol !== null) {
            $count = $this->anonymous_class_counts[$symbol] = ($this->anonymous_class_counts[$symbol] ?? 0) + 1;
            $this->anonymous_classes[$node->getStartFilePos()] = $symbol . ($count > 1 ? '#' . (string) $count : '');
        }

        if ($node instanceof Node\FunctionLike
            && ($node instanceof Node\PropertyHook ? $node->body : $node->getStmts()) !== null
        ) {
            $this->addSite(SiteKind::Return, $node);
        }

        if ($node instanceof Expr\Assign
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\AssignOp
            || $node instanceof Expr\PreInc
            || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostInc
            || $node instanceof Expr\PostDec
        ) {
            $this->addTargets($node->var, $node);
        } elseif ($node instanceof Stmt\Foreach_) {
            if ($node->keyVar !== null) {
                $this->addTargets($node->keyVar, $node);
            }

            $this->addTargets($node->valueVar, $node);
        } elseif ($node instanceof Stmt\Unset_) {
            foreach ($node->vars as $var) {
                $this->not_read[$var] = true;
            }
        }

        if (!$node instanceof Expr || isset($this->not_read[$node])) {
            return null;
        }

        if ($node instanceof PartialApplication) {
            $this->not_read[$node->call] = true;
        }

        $kind = self::getKind($node);

        if ($kind !== null) {
            $this->addSite($kind, $node);
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(Node $node): ?int
    {
        if ($this->on_class_like !== null && self::hasOwnNodeData($node)) {
            return null;
        }

        if ($node instanceof Stmt\Namespace_) {
            $this->namespace = '';
        } elseif ($this->getSymbolOf($node) !== null) {
            array_pop($this->symbols);
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    private static function hasOwnNodeData(Node $node): bool
    {
        return $node instanceof Stmt\ClassLike || $node instanceof Node\PropertyHook;
    }

    /**
     * The name of what the node declares, null for one that declares nothing a key names. A closure belongs to the
     * function around it: a number for it would change with each closure added before.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getSymbolOf(Node $node): ?string
    {
        $outer = (string) end($this->symbols);

        if ($node instanceof Stmt\ClassLike) {
            return $node->name !== null
                ? $this->namespace . $node->name->name
                : ($outer !== '' ? $outer . '/' : '') . self::getAnonymousClassLabel($node);
        }

        return match (true) {
            $node instanceof Stmt\Function_ => $this->namespace . $node->name->name,
            $node instanceof Stmt\ClassMethod, $node instanceof Node\PropertyHook
                => $outer . '::' . $node->name->name,
            $node instanceof Stmt\Property => $outer . '::$' . $node->props[0]->name->name,
            $node instanceof Node\Param && $node->hooks !== []
                && $node->var instanceof Expr\Variable && is_string($node->var->name)
                => $outer . '/$' . $node->var->name,
            default => null,
        };
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getAnonymousClassLabel(Stmt\ClassLike $class): string
    {
        $parent = $class instanceof Stmt\Class_ ? $class->extends ?? $class->implements[0] ?? null : null;

        if ($parent === null) {
            return 'class@anonymous';
        }

        $resolved_name = $parent->getAttribute('resolvedName');

        return ($resolved_name ?? $parent->toString()) . '@anonymous';
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getKind(Expr $node): ?SiteKind
    {
        if ($node instanceof PartialApplication) {
            $node = $node->call;
        }

        return match (true) {
            $node instanceof Expr\FuncCall => SiteKind::Call,
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => SiteKind::Method,
            $node instanceof Expr\StaticCall => SiteKind::StaticMethod,
            $node instanceof Expr\New_ => SiteKind::New,
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch => SiteKind::Property,
            $node instanceof Expr\StaticPropertyFetch => SiteKind::StaticProperty,
            default => null,
        };
    }

    /**
     * @param Assignment $assignment
     */
    private function addTargets(Expr $target, Node $assignment): void
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->addTargets($item->value, $assignment);
                }
            }

            return;
        }

        $this->not_read[$target] = true;
        $this->addSite(SiteKind::Assign, $target, $assignment);
    }

    /**
     * @param ?Assignment $assignment
     */
    private function addSite(SiteKind $kind, Node $node, ?Node $assignment = null): void
    {
        ($this->on_site)($kind, $node, (string) end($this->symbols), $assignment);
    }
}

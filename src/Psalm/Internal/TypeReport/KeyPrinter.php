<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use Override;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use Psalm\Node\Expr\PartialApplication;
use SplObjectStorage;

use function hash;
use function mb_strcut;
use function preg_replace;
use function strlen;

/**
 * Prints the expressions of a file on one line, without their comments and the bodies in them, so that editing these
 * leaves the key of the expression around them as it is
 *
 * An expression is printed from a copy, where the calls, the fetches and the bodies in it are replaced by their code.
 * So each of them is printed once, and a chain of calls takes a time linear in its length.
 *
 * @internal
 * @psalm-type Assignment = Assign|AssignRef|AssignOp|PreInc|PreDec|PostInc|PostDec|Foreach_
 */
final class KeyPrinter extends NodeVisitorAbstract
{
    private const MAX_LENGTH = 160;

    /** Of an expression within another one */
    private const MAX_INNER_LENGTH = 1_000;

    private const MAX_PART_LENGTH = 70;

    private readonly Standard $printer;

    /** @var SplObjectStorage<Expr, string> */
    private readonly SplObjectStorage $codes;

    /** The expression being copied */
    private ?Expr $copied = null;

    private ?Node $assignment = null;

    private string $assignment_code = '';

    public function __construct()
    {
        $this->printer = new Standard();
        $this->codes = new SplObjectStorage();
    }

    public function print(Expr $expr): string
    {
        return self::shorten($this->getCode($expr), self::MAX_LENGTH);
    }

    /**
     * The assignment as written, with the target if there may be others
     *
     * @param Assignment $assignment
     */
    public function printAssignment(Node $assignment, Expr $target): string
    {
        // its targets follow each other
        if ($this->assignment !== $assignment) {
            $this->assignment = $assignment;
            $this->assignment_code = $assignment instanceof Foreach_
                ? self::shorten($this->getForeachCode($assignment), self::MAX_LENGTH)
                : $this->print($assignment);
        }

        return !$assignment instanceof Foreach_ && $assignment->var === $target
            ? $this->assignment_code
            : $this->assignment_code . ' → ' . $this->print($target);
    }

    private function getForeachCode(Foreach_ $foreach): string
    {
        return 'foreach (' . $this->getCode($foreach->expr) . ' as '
            . ($foreach->keyVar !== null ? $this->getCode($foreach->keyVar) . ' => ' : '')
            . ($foreach->byRef ? '&' : '') . $this->getCode($foreach->valueVar) . ')';
    }

    private function getCode(Expr $expr): string
    {
        if (isset($this->codes[$expr])) {
            return $this->codes[$expr];
        }

        $outer = $this->copied;
        $this->copied = $expr;
        $copy = (new NodeTraverser($this))->traverse([$expr])[0] ?? null;
        $this->copied = $outer;

        $code = $this->printer->prettyPrintExpr($copy instanceof Expr ? $copy : $expr);

        if ($expr instanceof Expr\Closure || $expr instanceof Expr\Match_ || self::isAnonymousClass($expr)) {
            $code = (string) preg_replace('/\s*\{\s*\}$/D', ' {…}', $code);
        }

        return $this->codes[$expr] = self::shorten($code, self::MAX_INNER_LENGTH);
    }

    #[Override]
    public function enterNode(Node $node): Node
    {
        if ($node !== $this->copied
            && (self::isCall($node)
                || self::isFetch($node)
                || $node instanceof PartialApplication
                || $node instanceof Expr\Closure
                || $node instanceof Expr\ArrowFunction
                || $node instanceof Expr\Match_
                || self::isAnonymousClass($node))
        ) {
            return self::createPlaceholder($this->getCode($node));
        }

        if ($node instanceof PartialApplication) {
            $copy = clone $node->call;
            $copy->args = $node->args;
        } else {
            $copy = clone $node;
        }

        $copy->setAttribute('comments', []);

        if ($copy instanceof Scalar\String_) {
            // a heredoc takes several lines
            $copy->setAttribute('kind', Scalar\String_::KIND_SINGLE_QUOTED);
        } elseif ($copy instanceof Scalar\InterpolatedString) {
            $copy->setAttribute('kind', Scalar\String_::KIND_DOUBLE_QUOTED);
        } elseif ($copy instanceof Expr\Closure || $copy instanceof Class_) {
            $copy->attrGroups = [];
            $copy->stmts = [];
        } elseif ($copy instanceof Expr\ArrowFunction) {
            $copy->attrGroups = [];
            $copy->expr = self::createPlaceholder('…');
        } elseif ($copy instanceof Expr\Match_) {
            $copy->arms = [];
        } elseif ($copy instanceof Expr\StaticCall
            || $copy instanceof Expr\StaticPropertyFetch
            || $copy instanceof Expr\ClassConstFetch
        ) {
            // a name gets no parentheses, and these need none here
            if (self::isCall($copy->class) || self::isFetch($copy->class)) {
                $copy->class = new Name($this->getCode($copy->class));
            }
        } elseif ($copy instanceof Expr\New_ && self::isFetch($copy->class)) {
            $copy->class = new Name($this->getCode($copy->class));
        } elseif ($copy instanceof Expr\FuncCall && self::isCall($copy->name)) {
            $copy->name = new Name($this->getCode($copy->name));
        }

        return $copy;
    }

    /**
     * @psalm-assert-if-true Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node
     * @psalm-pure
     */
    private static function isCall(Node $node): bool
    {
        return $node instanceof Expr\FuncCall
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall;
    }

    /**
     * @psalm-assert-if-true Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $node
     * @psalm-pure
     */
    private static function isFetch(Node $node): bool
    {
        return $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\StaticPropertyFetch;
    }

    /**
     * @psalm-assert-if-true Expr\New_ $node
     * @psalm-capabilities read-props
     */
    private static function isAnonymousClass(Node $node): bool
    {
        return $node instanceof Expr\New_ && $node->class instanceof Class_;
    }

    private static function createPlaceholder(string $code): Expr\ConstFetch
    {
        return new Expr\ConstFetch(new Name($code));
    }

    /**
     * @psalm-pure
     */
    private static function shorten(string $code, int $max_length): string
    {
        return strlen($code) <= $max_length
            ? $code
            : mb_strcut($code, 0, self::MAX_PART_LENGTH, 'UTF-8') . ' … '
                . mb_strcut($code, -self::MAX_PART_LENGTH, null, 'UTF-8') . ' ~' . hash('xxh32', $code);
    }
}

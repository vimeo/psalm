<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Issue\InfiniteRecursion;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic\TNamedObject;

use function in_array;
use function is_array;
use function strtolower;

/**
 * Reports a call of a function or method to itself that runs on every path through it, before it can return
 *
 * @internal
 */
final class InfiniteRecursionAnalyzer
{
    /**
     * @param FunctionLikeAnalyzer<*> $source
     * @param list<Stmt> $stmts
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        array $stmts,
        ?string $context_self,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $storage = $source->getFunctionLikeStorage($statements_analyzer);

        if ($storage->has_yield) {
            // a call of a generator only creates it
            return;
        }

        if ($source instanceof MethodAnalyzer) {
            $method_id = $source->getMethodId($context_self);
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
            $own_id = (string) $declaring_method_id;
            $name = 'Method ' . $codebase->methods->getCasedMethodId($declaring_method_id);
        } elseif ($source instanceof FunctionAnalyzer) {
            $own_id = $source->getFunctionId();
            $name = 'Function ' . (string) $storage->cased_name;
        } else {
            return;
        }

        $found = self::findCall($statements_analyzer, $stmts, $own_id, $context_self, false);

        if ($found === null) {
            return;
        }

        [$call, $stmts_with_call] = $found;

        // the suppressions of the statements were removed after them
        $suppressed_issues = self::getStatementSuppressions($stmts_with_call);

        foreach ($statements_analyzer->getSuppressedIssues() as $key => $suppressed_issue) {
            if (isset($suppressed_issues[$key])) {
                $suppressed_issues[] = $suppressed_issue;
            } else {
                $suppressed_issues[$key] = $suppressed_issue;
            }
        }

        IssueBuffer::maybeAdd(
            new InfiniteRecursion(
                $name . '() calls itself on every path through it, so it never returns',
                new CodeLocation($statements_analyzer, $call),
            ),
            $suppressed_issues,
        );
    }

    /**
     * The call, with the statements it is in, from the outermost
     *
     * @param array<Stmt> $stmts
     * @param bool $caught whether the statements are in a try with a catch, so that what throws doesn't end the
     *                     function
     * @return array{Expr, non-empty-list<Stmt>}|null
     */
    private static function findCall(
        StatementsAnalyzer $statements_analyzer,
        array $stmts,
        string $own_id,
        ?string $context_self,
        bool $caught,
    ): ?array {
        foreach ($stmts as $stmt) {
            $found = match (true) {
                $stmt instanceof Stmt\Block
                    => self::findCall($statements_analyzer, $stmt->stmts, $own_id, $context_self, $caught),
                // the body of a do-while runs at least once, then its condition
                $stmt instanceof Stmt\Do_
                    => self::findCall(
                        $statements_analyzer,
                        [...$stmt->stmts, new Stmt\Expression($stmt->cond, $stmt->cond->getAttributes())],
                        $own_id,
                        $context_self,
                        $caught,
                    ),
                $stmt instanceof Stmt\TryCatch
                    => self::findCall(
                        $statements_analyzer,
                        $stmt->stmts,
                        $own_id,
                        $context_self,
                        $caught || $stmt->catches !== [],
                    ) ?? self::findCallInCatchOfThrow($statements_analyzer, $stmt, $own_id, $context_self, $caught)
                    ?? ($stmt->finally !== null && !self::mayStopBeforeFinally($statements_analyzer, $stmt)
                        ? self::findCall($statements_analyzer, $stmt->finally->stmts, $own_id, $context_self, $caught)
                        : null),
                default => self::findCallInStmt($statements_analyzer, $stmt, $own_id, $context_self, $caught),
            };

            if ($found !== null) {
                return [$found[0], [$stmt, ...$found[1]]];
            }

            if (ScopeAnalyzer::getControlActions([$stmt], $statements_analyzer->node_data, [])
                    !== [ScopeAnalyzer::ACTION_NONE]
                || self::mayStop($statements_analyzer, $stmt, $caught, null)
            ) {
                return null;
            }
        }

        return null;
    }

    /**
     * The call in the catch that a try whose body only throws a new object always runs
     *
     * @return array{Expr, non-empty-list<Stmt>}|null
     */
    private static function findCallInCatchOfThrow(
        StatementsAnalyzer $statements_analyzer,
        Stmt\TryCatch $stmt,
        string $own_id,
        ?string $context_self,
        bool $caught,
    ): ?array {
        if (!ScopeAnalyzer::onlyThrows($stmt->stmts)) {
            return null;
        }

        $throw = $stmt->stmts[0] ?? null;

        if (!$throw instanceof Stmt\Expression
            || !$throw->expr instanceof Expr\Throw_
            || !$throw->expr->expr instanceof Expr\New_
        ) {
            return null;
        }

        $thrown_type = $statements_analyzer->node_data->getType($throw->expr->expr);
        $thrown_class = $thrown_type !== null && $thrown_type->isSingleAtomic()
            ? $thrown_type->getSingleAtomic()
            : null;

        if (!$thrown_class instanceof TNamedObject) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        foreach ($stmt->catches as $catch) {
            foreach ($catch->types as $catch_type) {
                $catch_class = $codebase->classlikes->getUnAliasedName(ClassLikeAnalyzer::getFQCLNFromNameObject(
                    $catch_type,
                    $statements_analyzer->getAliases(),
                ));

                if (strtolower($catch_class) === strtolower($thrown_class->value)
                    || ($codebase->classOrInterfaceExists($thrown_class->value)
                        && $codebase->classExtendsOrImplements($thrown_class->value, $catch_class))
                ) {
                    return self::findCall($statements_analyzer, $catch->stmts, $own_id, $context_self, $caught);
                }
            }
        }

        return null;
    }

    /**
     * @return array{Expr, list<Stmt>}|null
     */
    private static function findCallInStmt(
        StatementsAnalyzer $statements_analyzer,
        Stmt $stmt,
        string $own_id,
        ?string $context_self,
        bool $caught,
    ): ?array {
        $exprs = self::getEvaluatedExprs($stmt);
        $call = self::findCallInNodes($statements_analyzer, $exprs, $own_id, $context_self);

        if ($call === null) {
            return null;
        }

        // the expressions run in order, so what follows the call doesn't stop it
        foreach ($exprs as $expr) {
            $stops = self::stopsOrReachesCall($statements_analyzer, $expr, $caught, $call);

            if ($stops === true) {
                return null;
            }

            if ($stops === false) {
                break;
            }
        }

        return [$call, []];
    }

    /**
     * Whether the node may end the function before the call: by a throw, an exit or a call that never returns, and in
     * a try with a catch, by any other call, which may throw
     */
    private static function mayStop(
        StatementsAnalyzer $statements_analyzer,
        Node $node,
        bool $caught,
        ?Expr $call,
    ): bool {
        return self::stopsOrReachesCall($statements_analyzer, $node, $caught, $call) === true;
    }

    /**
     * Whether the node, evaluated in PHP's order, may stop before the call (true), reaches the call first (false), or
     * does neither (null). The operands of a throw, an exit or a call run before it.
     */
    private static function stopsOrReachesCall(
        StatementsAnalyzer $statements_analyzer,
        Node $node,
        bool $caught,
        ?Expr $call,
    ): ?bool {
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
            return null;
        }

        foreach (self::getSubNodes($node) as $sub_node) {
            $result = self::stopsOrReachesCall($statements_analyzer, $sub_node, $caught, $call);

            if ($result !== null) {
                return $result;
            }
        }

        if ($node === $call) {
            return false;
        }

        if ($node instanceof Expr\Throw_
            || $node instanceof Expr\Exit_
            || ($caught && self::mayThrowWithoutACall($statements_analyzer, $node))
            || ($node instanceof Expr\CallLike
                && ($caught || $statements_analyzer->node_data->getType($node)?->isNever() === true))
        ) {
            return true;
        }

        return null;
    }

    /**
     * Whether the node may throw without calling a function: an include, an operation that may throw an
     * ArithmeticError, and a foreach over what may be a Traversable
     *
     * @psalm-capabilities read-props
     */
    private static function mayThrowWithoutACall(StatementsAnalyzer $statements_analyzer, Node $node): bool
    {
        return $node instanceof Expr\Include_
            || $node instanceof Expr\BinaryOp\Div
            || $node instanceof Expr\BinaryOp\Mod
            || $node instanceof Expr\BinaryOp\ShiftLeft
            || $node instanceof Expr\BinaryOp\ShiftRight
            || $node instanceof Expr\AssignOp\Div
            || $node instanceof Expr\AssignOp\Mod
            || $node instanceof Expr\AssignOp\ShiftLeft
            || $node instanceof Expr\AssignOp\ShiftRight
            || ($node instanceof Stmt\Foreach_
                && $statements_analyzer->node_data->getType($node->expr)?->isArray() !== true);
    }

    /**
     * Whether the try or a catch may end without running the finally: by exiting, looping forever or calling code
     * that never returns. A foreach over an array ends: it goes through a copy, unless it takes the items by reference
     */
    private static function mayStopBeforeFinally(StatementsAnalyzer $statements_analyzer, Stmt\TryCatch $stmt): bool
    {
        $stmts = $stmt->stmts;

        foreach ($stmt->catches as $catch) {
            $stmts = [...$stmts, ...$catch->stmts];
        }

        return (new NodeFinder())->findFirst(
            $stmts,
            static fn(Node $node): bool => $node instanceof Expr\Exit_
                || $node instanceof Stmt\While_
                || $node instanceof Stmt\Do_
                || $node instanceof Stmt\For_
                || ($node instanceof Stmt\Foreach_
                    && ($node->byRef
                        || $statements_analyzer->node_data->getType($node->expr)?->isArray() !== true))
                || $node instanceof Stmt\Goto_
                || ($node instanceof Expr\CallLike
                    && $statements_analyzer->node_data->getType($node)?->isNever() === true),
        ) !== null;
    }

    /**
     * The expressions of a statement that run whenever the statement does
     *
     * @return list<Expr>
     * @psalm-capabilities read-props
     */
    private static function getEvaluatedExprs(Stmt $stmt): array
    {
        return match (true) {
            $stmt instanceof Stmt\Expression => [$stmt->expr],
            $stmt instanceof Stmt\Return_ => $stmt->expr !== null ? [$stmt->expr] : [],
            $stmt instanceof Stmt\Echo_ => $stmt->exprs,
            $stmt instanceof Stmt\If_,
            $stmt instanceof Stmt\While_,
            $stmt instanceof Stmt\Switch_ => [$stmt->cond],
            $stmt instanceof Stmt\Foreach_ => [$stmt->expr],
            $stmt instanceof Stmt\For_ => [...$stmt->init, ...$stmt->cond],
            default => [],
        };
    }

    /**
     * @param array<Node> $nodes
     */
    private static function findCallInNodes(
        StatementsAnalyzer $statements_analyzer,
        array $nodes,
        string $own_id,
        ?string $context_self,
    ): ?Expr {
        foreach ($nodes as $node) {
            if ($node instanceof Expr && self::callsItself($statements_analyzer, $node, $own_id, $context_self)) {
                return $node;
            }

            $call = self::findCallInNodes(
                $statements_analyzer,
                self::getEvaluatedSubNodes($node),
                $own_id,
                $context_self,
            );

            if ($call !== null) {
                return $call;
            }
        }

        return null;
    }

    /**
     * The parts of a node that run whenever it does: not the branches of a condition, nor a closure body, nor the
     * rest of a `?->` chain
     *
     * @return list<Node>
     */
    private static function getEvaluatedSubNodes(Node $node): array
    {
        if ($node instanceof Node\FunctionLike
            || $node instanceof Stmt\ClassLike
            || $node instanceof Expr\Isset_
        ) {
            return [];
        }

        $always_evaluated = ExpressionAnalyzer::getAlwaysEvaluatedOperand($node);

        if ($always_evaluated !== null) {
            return [$always_evaluated];
        }

        if (($node instanceof Expr\MethodCall
                || $node instanceof Expr\PropertyFetch
                || $node instanceof Expr\ArrayDimFetch)
            && self::isInANullsafeChain($node->var)
        ) {
            return [$node->var];
        }

        return self::getSubNodes($node);
    }

    /**
     * Whether a `?->` in the expression may skip what is chained to it
     *
     * @psalm-capabilities read-props
     */
    private static function isInANullsafeChain(Expr $expr): bool
    {
        while (true) {
            if ($expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\NullsafePropertyFetch) {
                return true;
            }

            if (!$expr instanceof Expr\MethodCall
                && !$expr instanceof Expr\PropertyFetch
                && !$expr instanceof Expr\ArrayDimFetch
            ) {
                return false;
            }

            $expr = $expr->var;
        }
    }

    /**
     * @return list<Node>
     */
    private static function getSubNodes(Node $node): array
    {
        $sub_nodes = [];

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->$name;

            /** @var mixed $item */
            foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $item) {
                if ($item instanceof Node) {
                    $sub_nodes[] = $item;
                }
            }
        }

        return $sub_nodes;
    }

    /**
     * @param list<Stmt> $stmts
     * @return array<int, string>
     */
    private static function getStatementSuppressions(array $stmts): array
    {
        $suppressed_issues = [];

        foreach ($stmts as $stmt) {
            foreach ($stmt->getComments() as $comment) {
                if (!$comment instanceof Doc) {
                    continue;
                }

                try {
                    $docblock = DocComment::parsePreservingLength($comment);
                } catch (DocblockParseException) {
                    continue;
                }

                $suppressed_issues += DocblockParser::getSuppressedIssues($docblock->tags['psalm-suppress'] ?? []);
            }
        }

        return $suppressed_issues;
    }

    private static function callsItself(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        string $own_id,
        ?string $context_self,
    ): bool {
        if ($expr instanceof Expr\CallLike && $expr->isFirstClassCallable()) {
            return false;
        }

        if ($expr instanceof Expr\FuncCall) {
            return $expr->name instanceof Node\Name
                && $statements_analyzer->codebase->functions->getCalledFunctionId($expr->name, $statements_analyzer)
                    === $own_id;
        }

        if ($context_self === null) {
            return false;
        }

        if ($expr instanceof Expr\MethodCall) {
            $runs_on_this = $expr->var instanceof Expr\Variable && $expr->var->name === 'this';
        } elseif ($expr instanceof Expr\StaticCall) {
            $runs_on_this = $expr->class instanceof Node\Name
                && in_array($expr->class->toLowerString(), ['self', 'static'], true);
        } else {
            return false;
        }

        if (!$runs_on_this || !$expr->name instanceof Node\Identifier) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = new MethodIdentifier($context_self, $expr->name->toLowerString());

        return (string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id) === $own_id;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;

use function count;
use function in_array;
use function is_string;
use function preg_match;
use function strtolower;

/**
 * What the code that isn't analysed uses: it isn't unused
 *
 * The objects it uses aren't known, so a method or property is used when its name is there
 *
 * @internal
 */
final class UnanalyzedCodeReferences
{
    /** Can't start a name, so that this is no name of a member used on a mixed value */
    private const PREFIX = '?';

    /**
     * An expression that a `return` or a `throw` takes, and that isn't analysed: the variables it reads are used, and
     * the analysis goes on
     */
    public static function addExitExpression(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        Context $context,
    ): void {
        // nothing runs after it in its scope, so its value doesn't have to be known
        $statements_analyzer->analysis_stopped = false;
        $statements_analyzer->unanalyzed_exit_expressions[] = $expr;

        if ($statements_analyzer->variable_use_graph === null) {
            return;
        }

        foreach ((new PhpParser\NodeFinder())->find([$expr], self::mayNameAVariable(...)) as $node) {
            $name = $node instanceof PhpParser\Node\Scalar\String_
                ? $node->value
                : ($node instanceof Expr\Variable ? $node->name : null);

            if (!is_string($name)) {
                continue;
            }

            foreach ($context->vars_in_scope['$' . $name]->parent_nodes ?? [] as $parent_node) {
                $statements_analyzer->variable_use_graph->addPath(
                    $parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                );
            }
        }
    }

    /**
     * @psalm-pure
     */
    private static function mayNameAVariable(PhpParser\Node $node): bool
    {
        // a string does in `compact('name')`
        return $node instanceof Expr\Variable || $node instanceof PhpParser\Node\Scalar\String_;
    }

    /**
     * @param array<PhpParser\Node> $nodes the code of a scope that isn't analysed
     */
    public static function add(StatementsAnalyzer $statements_analyzer, array $nodes, Context $context): void
    {
        $codebase = $statements_analyzer->getCodebase();
        $aliases = $statements_analyzer->getAliases();
        $caller = $context->calling_method_id ?? $statements_analyzer->getFileName();

        foreach ((new PhpParser\NodeFinder())->find($nodes, self::isReference(...)) as $node) {
            $member = null;

            if ($node instanceof PhpParser\Node\Name) {
                if (!in_array(strtolower($node->toString()), ['self', 'static', 'parent'], true)) {
                    $codebase->addReferenceToClass(
                        strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node, $aliases)),
                        null,
                        $context,
                    );
                }
            } elseif ($node instanceof Expr\New_) {
                self::addReferenceToConstructor($node, $statements_analyzer, $context);
            } elseif ($node instanceof PhpParser\Node\Scalar\String_) {
                // the callable `'A::name'`
                if (preg_match('/::(\w+)$/D', $node->value, $matches) === 1) {
                    $member = strtolower($matches[1]);
                }
            } elseif ($node instanceof Expr\Array_) {
                // the callable `[$object, 'name']`
                if (count($node->items) === 2 && $node->items[1]->value instanceof PhpParser\Node\Scalar\String_) {
                    $member = strtolower($node->items[1]->value->value);
                }
            } elseif (($node instanceof Expr\MethodCall
                    || $node instanceof Expr\NullsafeMethodCall
                    || $node instanceof Expr\StaticCall)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $member = $node->name->toLowerString();
            } elseif (($node instanceof Expr\PropertyFetch
                    || $node instanceof Expr\NullsafePropertyFetch
                    || $node instanceof Expr\StaticPropertyFetch)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $member = '$' . $node->name->name;
            }

            if ($member !== null) {
                self::addMember($codebase, $member, $caller);
            }
        }

        if ((new PhpParser\NodeFinder())->findFirst($nodes, self::isDynamicReference(...)) === null) {
            return;
        }

        // any string of the scope may be the name
        foreach ((new PhpParser\NodeFinder())->findInstanceOf(
            $statements_analyzer->getOutermostStatements(),
            PhpParser\Node\Scalar\String_::class,
        ) as $string) {
            if (preg_match('/^\w+$/D', $string->value) === 1) {
                self::addMember($codebase, strtolower($string->value), $caller);
                self::addMember($codebase, '$' . $string->value, $caller);
            }
        }
    }

    private static function addMember(Codebase $codebase, string $member, string $caller): void
    {
        $codebase->analyzer->addMixedMemberName($member, $caller);
        $codebase->analyzer->addMixedMemberName(self::PREFIX . $member, $caller);
    }

    /**
     * Whether the node is `$object->$name`, `A::$name()` or may be the callable `[$object, $name]`
     *
     * @psalm-capabilities read-props
     */
    private static function isDynamicReference(PhpParser\Node $node): bool
    {
        if ($node instanceof Expr\Array_) {
            return count($node->items) === 2 && !$node->items[1]->value instanceof PhpParser\Node\Scalar\String_;
        }

        return ($node instanceof Expr\MethodCall
                || $node instanceof Expr\NullsafeMethodCall
                || $node instanceof Expr\StaticCall
                || $node instanceof Expr\PropertyFetch
                || $node instanceof Expr\NullsafePropertyFetch
                || $node instanceof Expr\StaticPropertyFetch)
            && !$node->name instanceof PhpParser\Node\Identifier;
    }

    /**
     * @param string $member a method name in lower case, or a property name with its `$`
     * @psalm-mutation-free
     */
    public static function mayUse(Codebase $codebase, string $member): bool
    {
        return $codebase->analyzer->hasMixedMemberName(self::PREFIX . $member);
    }

    private static function addReferenceToConstructor(
        Expr\New_ $node,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): void {
        if (!$node->class instanceof PhpParser\Node\Name) {
            return;
        }

        $codebase = $statements_analyzer->getCodebase();

        $fq_class_name = match (strtolower($node->class->toString())) {
            'self', 'static' => $context->self,
            'parent' => $statements_analyzer->getParentFQCLN(),
            default => ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $statements_analyzer->getAliases()),
        };

        if ($fq_class_name === null || !$codebase->classlike_storage_provider->has($fq_class_name)) {
            return;
        }

        $constructor_id = $codebase->methods->getDeclaringMethodId(new MethodIdentifier($fq_class_name, '__construct'));

        if ($constructor_id !== null) {
            $codebase->addReferenceToFunctionLike(strtolower((string) $constructor_id), null, $context, true);
        }
    }

    /**
     * @psalm-pure
     */
    private static function isReference(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Name
            || $node instanceof PhpParser\Node\Scalar\String_
            || $node instanceof Expr\Array_
            || $node instanceof Expr\New_
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall
            || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\StaticPropertyFetch;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;

use function array_all;
use function count;
use function in_array;
use function is_string;
use function preg_match;
use function str_starts_with;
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
                if (self::mayBeACallable($node) && $node->items[1]->value instanceof PhpParser\Node\Scalar\String_) {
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

        $dynamic_references = (new PhpParser\NodeFinder())->find($nodes, self::isDynamicReference(...));

        if (!$dynamic_references) {
            return;
        }

        foreach ($dynamic_references as $node) {
            $fq_class_name = self::getClassOfDynamicReference($node, $statements_analyzer, $context);

            if ($fq_class_name !== null) {
                self::addMember($codebase, strtolower($fq_class_name) . '::', $caller);
                self::addMember($codebase, strtolower($fq_class_name) . '::$', $caller);
            }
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
            return self::mayBeACallable($node) && !$node->items[1]->value instanceof PhpParser\Node\Scalar\String_;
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
     * Whether the array has the two items of a callable, none of which is a number or an array
     *
     * @psalm-capabilities read-props
     */
    private static function mayBeACallable(Expr\Array_ $array): bool
    {
        return count($array->items) === 2
            && array_all(
                $array->items,
                static fn(PhpParser\Node\ArrayItem $item): bool => $item->key === null
                    && !$item->unpack
                    && !$item->value instanceof PhpParser\Node\Scalar\Int_
                    && !$item->value instanceof PhpParser\Node\Scalar\Float_
                    && !$item->value instanceof Expr\Array_,
            );
    }

    /**
     * The class whose member a dynamic name is, when the code names it
     */
    private static function getClassOfDynamicReference(
        PhpParser\Node $node,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): ?string {
        $class = match (true) {
            $node instanceof Expr\MethodCall,
            $node instanceof Expr\NullsafeMethodCall,
            $node instanceof Expr\PropertyFetch,
            $node instanceof Expr\NullsafePropertyFetch => $node->var,
            $node instanceof Expr\StaticCall, $node instanceof Expr\StaticPropertyFetch => $node->class,
            $node instanceof Expr\Array_ => $node->items[0]->value,
            default => null,
        };

        if ($class instanceof Expr\ClassConstFetch
            && $class->name instanceof PhpParser\Node\Identifier
            && $class->name->toLowerString() === 'class'
        ) {
            $class = $class->class;
        }

        if ($class instanceof Expr\Variable) {
            return $class->name === 'this' ? $context->self : null;
        }

        return $class instanceof PhpParser\Node\Name
            ? self::getClassName($class, $statements_analyzer, $context)
            : null;
    }

    private static function getClassName(
        PhpParser\Node\Name $name,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): ?string {
        return match (strtolower($name->toString())) {
            'self', 'static' => $context->self,
            'parent' => $statements_analyzer->getParentFQCLN(),
            default => ClassLikeAnalyzer::getFQCLNFromNameObject($name, $statements_analyzer->getAliases()),
        };
    }

    /**
     * @param string $member a method name in lower case, or a property name with its `$`
     * @psalm-capabilities read-props
     */
    public static function mayUse(Codebase $codebase, string $fq_class_name, string $member): bool
    {
        return $codebase->analyzer->hasMixedMemberName(self::PREFIX . $member)
            || $codebase->analyzer->hasMixedMemberName(
                self::PREFIX . strtolower($fq_class_name) . (str_starts_with($member, '$') ? '::$' : '::'),
            );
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

        $fq_class_name = self::getClassName($node->class, $statements_analyzer, $context);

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

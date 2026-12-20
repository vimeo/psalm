<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\ClassLikeStorage;

use function count;
use function explode;
use function in_array;
use function is_string;
use function preg_match;
use function spl_object_id;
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
     * The variables that the code reads are used
     *
     * @param list<PhpParser\Node> $nodes
     */
    public static function addVariables(VariableUseGraph $graph, array $nodes, Context $context): void
    {
        $assigned_nodes = self::getAssignedNodes($nodes);
        $node_finder = new PhpParser\NodeFinder();
        $read_nodes = $node_finder->findInstanceOf($nodes, Expr\Variable::class);

        if ($node_finder->findFirst($nodes, self::readsVariablesByName(...)) !== null) {
            $strings = $node_finder->findInstanceOf($nodes, PhpParser\Node\Scalar\String_::class);
            $read_nodes = [...$read_nodes, ...$strings];
        }

        foreach ($read_nodes as $node) {
            $name = $node instanceof Expr\Variable ? $node->name : $node->value;

            if (!is_string($name) || isset($assigned_nodes[spl_object_id($node)])) {
                continue;
            }

            foreach ($context->vars_in_scope['$' . $name]->parent_nodes ?? [] as $parent_node) {
                $graph->addPath(
                    $parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                );
            }
        }
    }

    /**
     * The variables and properties that an assignment writes, and doesn't read, by object id
     *
     * @param array<PhpParser\Node> $nodes
     * @return array<int, true>
     */
    private static function getAssignedNodes(array $nodes): array
    {
        $assigned_nodes = [];

        foreach ((new PhpParser\NodeFinder())->findInstanceOf($nodes, Expr\Assign::class) as $assignment) {
            $assigned_nodes[spl_object_id($assignment->var)] = true;
        }

        return $assigned_nodes;
    }

    /**
     * Whether the node is `$$name` or `compact('name')`
     *
     * @psalm-capabilities read-props
     */
    private static function readsVariablesByName(PhpParser\Node $node): bool
    {
        return ($node instanceof Expr\Variable && !is_string($node->name))
            || ($node instanceof Expr\FuncCall
                && $node->name instanceof PhpParser\Node\Name
                && strtolower($node->name->getLast()) === 'compact');
    }

    /**
     * @param array<PhpParser\Node> $nodes the code of a scope that isn't analysed
     */
    public static function add(StatementsAnalyzer $statements_analyzer, array $nodes, Context $context): void
    {
        $codebase = $statements_analyzer->getCodebase();
        $aliases = $statements_analyzer->getAliases();
        $caller = $context->calling_method_id ?? $statements_analyzer->getFileName();

        $assigned_nodes = self::getAssignedNodes($nodes);

        foreach ((new PhpParser\NodeFinder())->find($nodes, self::isReference(...)) as $node) {
            $member = null;

            if ($node instanceof PhpParser\Node\Name) {
                if (!in_array(strtolower($node->toString()), ['self', 'static', 'parent'], true)) {
                    $codebase->addReferenceToClass(
                        strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node, $aliases)),
                        null,
                        $context,
                        $statements_analyzer->getFilePath(),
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
                $method = self::getCallableParts($node)[1] ?? null;

                if ($method instanceof PhpParser\Node\Scalar\String_) {
                    $member = strtolower($method->value);
                }
            } elseif (($node instanceof Expr\MethodCall
                    || $node instanceof Expr\NullsafeMethodCall
                    || $node instanceof Expr\StaticCall)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $member = $node->name->toLowerString();
            } elseif (self::isPropertyFetch($node)
                && $node->name instanceof PhpParser\Node\Identifier
                && !isset($assigned_nodes[spl_object_id($node)])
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

        $prefixes = [];

        foreach ($dynamic_references as $node) {
            $prefix = self::isPropertyFetch($node) ? '$' : '';
            $prefixes[$prefix] = true;
            $fq_class_name = self::getClassOfDynamicReference($node, $statements_analyzer, $context);

            if ($fq_class_name !== null) {
                self::addMember($codebase, strtolower($fq_class_name) . '::' . $prefix, $caller);
            }
        }

        // any string of the scope may be the name
        foreach ((new PhpParser\NodeFinder())->findInstanceOf(
            $statements_analyzer->getOutermostStatements(),
            PhpParser\Node\Scalar\String_::class,
        ) as $string) {
            if (preg_match('/^\w+$/D', $string->value) !== 1) {
                continue;
            }

            foreach ($prefixes as $prefix => $_) {
                self::addMember(
                    $codebase,
                    $prefix === '' ? strtolower($string->value) : '$' . $string->value,
                    $caller,
                );
            }
        }
    }

    /**
     * @psalm-assert-if-true Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $node
     * @psalm-pure
     */
    private static function isPropertyFetch(PhpParser\Node $node): bool
    {
        return $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\StaticPropertyFetch;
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
            $parts = self::getCallableParts($node);

            return $parts !== null && !$parts[1] instanceof PhpParser\Node\Scalar\String_;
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
     * The object or class, and the method, of an array that may be a callable: two items without a key, none of which
     * is a number or an array
     *
     * @return array{Expr, Expr}|null
     * @psalm-capabilities read-props
     */
    private static function getCallableParts(Expr\Array_ $array): ?array
    {
        $parts = [];

        foreach ($array->items as $item) {
            if ($item->key !== null
                || $item->unpack
                || $item->value instanceof PhpParser\Node\Scalar\Int_
                || $item->value instanceof PhpParser\Node\Scalar\Float_
                || $item->value instanceof Expr\Array_
            ) {
                return null;
            }

            $parts[] = $item->value;
        }

        return count($parts) === 2 ? $parts : null;
    }

    /**
     * The class whose member a dynamic name may be: only the class of the code calls its own private members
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
            $node instanceof Expr\Array_ => self::getCallableParts($node)[0] ?? null,
            default => null,
        };

        if ($class instanceof Expr\ClassConstFetch
            && $class->name instanceof PhpParser\Node\Identifier
            && $class->name->toLowerString() === 'class'
        ) {
            $class = $class->class;
        }

        if ($class instanceof Expr\Variable) {
            // most arrays of two variables are no callable
            return $class->name === 'this' || !$node instanceof Expr\Array_ ? $context->self : null;
        }

        if ($class instanceof PhpParser\Node\Name) {
            return self::getClassName($class, $statements_analyzer, $context);
        }

        return $node instanceof Expr\Array_ ? null : $context->self;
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
     * @param ClassLikeAnalyzer::VISIBILITY_* $visibility
     * @psalm-capabilities read-props
     */
    public static function mayUse(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $member,
        int $visibility,
    ): bool {
        $names = $codebase->analyzer->getMixedMemberNames();
        $any_member = strtolower($class_storage->name) . (str_starts_with($member, '$') ? '::$' : '::');
        $callers = ($names[self::PREFIX . $member] ?? []) + ($names[self::PREFIX . $any_member] ?? []);

        if ($visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
            return $callers !== [];
        }

        foreach ($callers as $caller => $_) {
            $calling_class = strtolower(explode('::', $caller)[0]);

            if ($calling_class === strtolower($class_storage->name)
                || isset($class_storage->used_traits[$calling_class])
            ) {
                return true;
            }
        }

        return false;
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
            $codebase->addReferenceToFunctionLike(
                strtolower((string) $constructor_id),
                null,
                $context,
                true,
                $statements_analyzer->getFilePath(),
            );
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

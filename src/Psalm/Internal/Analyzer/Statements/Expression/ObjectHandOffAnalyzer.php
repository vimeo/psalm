<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\TypeVisitor\FreshnessForgetter;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function in_array;
use function is_array;
use function is_string;
use function str_contains;
use function str_ends_with;
use function strcspn;
use function strtolower;
use function substr;

/**
 * An object a generator yields or a fiber is suspended with, or one a generator or a fiber is given, is held by the
 * code at the other end while this one goes on. If it was created here, it is no longer exclusively its own: what it
 * then does to the object is an effect, and what it reads from it may have changed.
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ObjectHandOffAnalyzer
{
    /** The methods that hand their arguments to the code of the generator or fiber */
    private const HAND_OFF_METHODS = [
        'generator' => ['send', 'throw'],
        'fiber' => ['suspend', 'start', 'resume', 'throw'],
    ];

    /**
     * @param list<Arg> $args
     * @param Expr|null $receiver what the method is called on
     */
    public static function analyzeCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeStorage $storage,
        array $args,
        ?Expr $receiver = null,
    ): void {
        if (!self::handsOverObjects($statements_analyzer, $storage)) {
            return;
        }

        foreach ($args as $arg) {
            self::forgetFreshness(
                $statements_analyzer,
                $context,
                $arg->value,
                $statements_analyzer->node_data->getType($arg->value),
            );
        }

        if ($receiver !== null && self::handsOverThis($statements_analyzer, $storage)) {
            self::forgetFreshness(
                $statements_analyzer,
                $context,
                $receiver,
                $statements_analyzer->node_data->getType($receiver),
            );
        }
    }

    /**
     * A call of a closure made of a closure, a function or a method: what it holds is what it captured, or the object
     * of the method
     *
     * @param list<Arg> $args
     */
    public static function analyzeClosureCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $callable_id,
        array $args,
        Expr $closure,
    ): void {
        $storage = self::getCallableStorage($statements_analyzer, $callable_id);

        if ($storage !== null) {
            self::analyzeCall($statements_analyzer, $context, $storage, $args, $closure);
        }
    }

    private static function getCallableStorage(
        StatementsAnalyzer $statements_analyzer,
        string $callable_id,
    ): ?FunctionLikeStorage {
        if (str_ends_with($callable_id, ':-:closure')) {
            return FunctionCallReturnTypeFetcher::getClosureStorage($statements_analyzer, $callable_id);
        }

        $codebase = $statements_analyzer->getCodebase();

        if ($callable_id === '') {
            return null;
        }

        if (!str_contains($callable_id, '::')) {
            try {
                return $codebase->functions->getStorage($statements_analyzer, strtolower($callable_id));
            } catch (UnexpectedValueException) {
                return null;
            }
        }

        $method_id = MethodIdentifier::wrap($callable_id);

        if (!$codebase->classlike_storage_provider->has(
            $codebase->classlikes->getUnAliasedName($method_id->fq_class_name),
        )) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        return $declaring_method_id !== null && $codebase->methods->hasStorage($declaring_method_id)
            ? $codebase->methods->getStorage($declaring_method_id)
            : null;
    }

    /**
     * Whether a call may hand the objects it is given to other code, itself or in the function-likes it calls by name
     */
    private static function handsOverObjects(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
    ): bool {
        return self::isHandOff($storage) || array_any(
            GlobalAnalyzer::getFunctionLikesCalledBy($statements_analyzer, $storage),
            static fn(FunctionLikeStorage $callee): bool => $callee->hands_over_objects,
        );
    }

    /**
     * Whether a method may hand over the object it is called on, or what that holds
     */
    public static function handsOverThis(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
    ): bool {
        return $storage->hands_over_this || array_any(
            GlobalAnalyzer::getFunctionLikesCalledBy($statements_analyzer, $storage),
            // which it may be given
            static fn(FunctionLikeStorage $callee): bool => $callee->hands_over_this || $callee->hands_over_objects,
        );
    }

    /**
     * What a call costs for writing the object it handed over: `write-props`, as the object isn't exclusively the
     * caller's any more
     *
     * @param CapabilitySet $callee_capabilities
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function getWritesAfterHandOff(bool $hands_over_receiver, int $callee_capabilities): int
    {
        return $hands_over_receiver && ($callee_capabilities & Capabilities::WRITE_THIS_PROPS) !== 0
            ? Capabilities::WRITE_PROPS
            : Capabilities::NONE;
    }

    /** @psalm-capabilities read-props */
    private static function isHandOff(FunctionLikeStorage $storage): bool
    {
        return $storage->hands_over_objects
            || ($storage instanceof MethodStorage
                && $storage->cased_name !== null
                && in_array(
                    strtolower($storage->cased_name),
                    self::HAND_OFF_METHODS[strtolower($storage->defining_fqcln ?? '')] ?? [],
                    true,
                ));
    }

    /**
     * @param Union|null $type what is handed over with the expression
     */
    public static function forgetFreshness(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr $expr,
        ?Union $type,
    ): void {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer || ($type !== null && self::holdsNoObject($type))) {
            return;
        }

        $fresh_types = [];

        foreach ($context->vars_in_scope as $var_id => $var_type) {
            $forgetter = new FreshnessForgetter();
            $forgetter->traverse($var_type);

            if ($forgetter->forgot) {
                $fresh_types[$var_id] = $var_type;
            }
        }

        if ($fresh_types === []) {
            return;
        }

        $held_elsewhere = [];
        self::collectHolders($statements_analyzer, $expr, $held_elsewhere);

        foreach ($source->getFunctionLikeNode()->getStmts() ?? [] as $stmt) {
            self::collectAliased($statements_analyzer, $stmt, null, null, $held_elsewhere);
        }

        foreach ($fresh_types as $var_id => $var_type) {
            // `$object->property` and `$array['key']` are part of what the variable holds
            if (isset($held_elsewhere[substr($var_id, 0, strcspn($var_id, '[-'))])) {
                $context->vars_in_scope[$var_id] = $var_type;
            }
        }
    }

    /**
     * The variables whose objects the value of an expression may be, or hold
     *
     * @param array<string, true> $var_ids
     */
    private static function collectHolders(
        StatementsAnalyzer $statements_analyzer,
        Node $node,
        array &$var_ids,
    ): void {
        if ($node instanceof Expr) {
            $type = $statements_analyzer->node_data->getType($node);

            if ($type !== null && self::holdsNoObject($type)) {
                return;
            }
        }

        if ($node instanceof Variable) {
            if (is_string($node->name)) {
                $var_ids['$' . $node->name] = true;
            }

            return;
        }

        foreach (self::getSubNodes($node) as $sub_node) {
            self::collectHolders($statements_analyzer, $sub_node, $var_ids);
        }
    }

    /**
     * The variables whose object something else may hold too: those that are assigned from or to something else,
     * passed, captured or kept in anything
     *
     * @param array<string, true> $var_ids
     */
    private static function collectAliased(
        StatementsAnalyzer $statements_analyzer,
        Node $node,
        ?Node $parent,
        ?Node $grandparent,
        array &$var_ids,
    ): void {
        if ($node instanceof Variable) {
            if (is_string($node->name)
                && !self::isOnlyLookedAt($statements_analyzer, $node, $parent, $grandparent)
            ) {
                $var_ids['$' . $node->name] = true;
            }

            return;
        }

        if ($node instanceof Closure) {
            foreach ($node->uses as $use) {
                if (is_string($use->var->name)) {
                    $var_ids['$' . $use->var->name] = true;
                }
            }

            return;
        }

        if ($node instanceof ArrowFunction) {
            foreach ((new NodeFinder())->findInstanceOf([$node->expr], Variable::class) as $variable) {
                if (is_string($variable->name)) {
                    $var_ids['$' . $variable->name] = true;
                }
            }

            return;
        }

        if ($node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassLike
            // what it yields is handed over there
            || ($node instanceof Expr\Yield_ && !$node->value instanceof Expr\Assign)
        ) {
            return;
        }

        foreach (self::getSubNodes($node) as $sub_node) {
            self::collectAliased($statements_analyzer, $sub_node, $node, $parent, $var_ids);
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isOnlyLookedAt(
        StatementsAnalyzer $statements_analyzer,
        Variable $node,
        ?Node $parent,
        ?Node $grandparent,
    ): bool {
        if ($parent instanceof Expr\Assign && $parent->var === $node) {
            return $parent->expr instanceof Expr\New_
                || $parent->expr instanceof Expr\Clone_
                || $parent->expr instanceof Expr\CallLike
                || $parent->expr instanceof Closure
                || $parent->expr instanceof ArrowFunction
                || $parent->expr instanceof Node\Scalar
                || $parent->expr instanceof Expr\ConstFetch
                || $parent->expr instanceof Expr\Array_;
        }

        if ($parent instanceof Arg) {
            // a function given nothing else has nothing to keep it in
            return $grandparent instanceof Expr\FuncCall
                && $grandparent->name instanceof Node\Name
                && $grandparent->args === [$parent]
                && self::givesNoObject($statements_analyzer, $grandparent);
        }

        if (($parent instanceof Expr\MethodCall
                || $parent instanceof Expr\NullsafeMethodCall
                || $parent instanceof Expr\PropertyFetch
                || $parent instanceof Expr\NullsafePropertyFetch
                || $parent instanceof Expr\ArrayDimFetch)
            && $parent->var === $node
        ) {
            if ($grandparent instanceof Stmt\Expression
                || ($grandparent instanceof Expr\Assign && $grandparent->var === $parent)
            ) {
                return true;
            }

            return self::givesNoObject($statements_analyzer, $parent);
        }

        return ($parent instanceof Expr\AssignOp && !$parent instanceof Expr\AssignOp\Coalesce)
            || ($parent instanceof Expr\BinaryOp && !$parent instanceof Expr\BinaryOp\Coalesce)
            || $parent instanceof Expr\PreInc
            || $parent instanceof Expr\PreDec
            || $parent instanceof Expr\PostInc
            || $parent instanceof Expr\PostDec
            || $parent instanceof Expr\Instanceof_
            || $parent instanceof Expr\Isset_
            || $parent instanceof Expr\Empty_
            || $parent instanceof Expr\Clone_
            || $parent instanceof Expr\BooleanNot
            || $parent instanceof Expr\Print_
            || $parent instanceof Node\Scalar\InterpolatedString
            || $parent instanceof Stmt\Unset_
            || $parent instanceof Stmt\Echo_
            || $parent instanceof Stmt\Expression
            || $parent instanceof Stmt\Return_
            || ($parent instanceof Stmt\Foreach_
                && $parent->expr === $node
                && self::givesNoObject($statements_analyzer, $parent->valueVar));
    }

    /**
     * An expression without a type is yet to be analyzed: it gave nothing so far
     *
     * @psalm-capabilities read-props
     */
    private static function givesNoObject(StatementsAnalyzer $statements_analyzer, Expr $expr): bool
    {
        $type = $statements_analyzer->node_data->getType($expr);

        return $type === null || self::holdsNoObject($type);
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
     * Only scalars and arrays of them: not even a closure or an iterator, which may hold an object
     *
     * @psalm-pure
     */
    private static function holdsNoObject(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                if (!self::holdsNoObject($atomic_type->type_params[1])) {
                    return false;
                }
            } elseif ($atomic_type instanceof TKeyedArray) {
                if (!self::holdsNoObject($atomic_type->getGenericValueType())) {
                    return false;
                }
            } elseif (!$atomic_type instanceof Scalar
                && !$atomic_type instanceof TEnumCase
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TVoid
                && !$atomic_type instanceof TNever
            ) {
                return false;
            }
        }

        return true;
    }
}

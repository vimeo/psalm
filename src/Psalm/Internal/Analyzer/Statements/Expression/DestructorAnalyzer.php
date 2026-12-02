<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\DestroyedObjectFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function in_array;
use function spl_object_id;
use function str_ends_with;
use function strpos;
use function strtolower;
use function substr;

/**
 * Destroying an object calls its destructor, an implicit call like `__toString` or `offsetGet`:
 * it happens where the object dies, which is where its last holder is unset, dropped as a
 * temporary, or goes out of scope.
 *
 * @internal
 */
final class DestructorAnalyzer
{
    /**
     * The destructor an instance of a class runs, own or inherited.
     *
     * @psalm-mutation-free
     */
    public static function getDestructorId(Codebase $codebase, string $fq_class_name): ?MethodIdentifier
    {
        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return null;
        }

        return $codebase->classlike_storage_provider->get($fq_class_name)->declaring_method_ids['__destruct'] ?? null;
    }

    /**
     * Charges the destructors of the objects a value of $type may hold, since the value is
     * destroyed here. The destroyed object is the destructor's own: what it does to it is fine.
     */
    public static function chargeDestruction(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $type,
        string $what,
        PhpParser\Node $node,
    ): void {
        $codebase = $statements_analyzer->getCodebase();

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            $destructor_id = self::getDestructorId($codebase, $atomic_type->value);

            if ($destructor_id === null) {
                continue;
            }

            $destructor = $codebase->methods->getStorage($destructor_id);

            $statements_analyzer->signalMutation(
                $destructor->capabilities & ~Capabilities::RECEIVER_LOCAL,
                $context,
                'destroying ' . $what . ' (' . $codebase->methods->getCasedMethodId($destructor_id) . ')',
                ImpureMethodCall::class,
                $node,
                $destructor->capabilities,
                false,
                $destructor,
                true,
            );
        }
    }

    /**
     * Charges the destructors of the objects the target of an assignment held before it: the
     * assignment drops them. Only the declared destructors of known classes count: what a
     * mixed, object or template value holds is unknown.
     */
    public static function chargeOverwrite(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $assign_var,
        ?string $var_id,
        Union $assign_value_type,
    ): void {
        $held_type = self::getHeldType($statements_analyzer, $context, $assign_var, $assign_value_type);

        if ($held_type === null) {
            return;
        }

        self::chargeDestruction(
            $statements_analyzer,
            $context,
            $held_type,
            'the old value of ' . ($var_id ?? 'the assigned variable'),
            $assign_var,
        );
    }

    /**
     * What a variable, property or array element holds before it is assigned, as far as the
     * context knows it without analysing the target: its type in scope, else the declared type
     * of the property or the value type of the array holding it. An appended element holds
     * nothing.
     */
    private static function getHeldType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        ?Union $assign_value_type = null,
    ): ?Union {
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            && $expr->var instanceof PhpParser\Node\Expr\Variable
            && $expr->var->name === 'this'
            && $context->calling_method_id !== null
            && (str_ends_with($context->calling_method_id, '::__construct')
                || str_ends_with($context->calling_method_id, '::__clone'))
        ) {
            // a property a constructor sets is still uninitialized or holds its default (never an
            // object with a destructor), and the original of a clone still holds what it resets
            return null;
        }

        if ($var_id !== null && isset($context->vars_in_scope[$var_id])) {
            return $context->vars_in_scope[$var_id];
        }

        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            // a variable first assigned in a loop body holds the previous iteration's value, which
            // the loop analysis forgets: assume one like the value assigned now
            return $var_id !== null
                && $context->loop_scope !== null
                && isset($context->vars_possibly_in_scope[$var_id])
                ? $assign_value_type
                : null;
        }

        $codebase = $statements_analyzer->getCodebase();

        if ($expr instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            $separator = $var_id === null ? false : strpos($var_id, '::$');

            if ($var_id === null || $separator === false) {
                return null;
            }

            return self::getDeclaredPropertyType(
                $statements_analyzer,
                substr($var_id, 0, $separator),
                substr($var_id, $separator + 3),
            );
        }

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch) {
            if (!$expr->name instanceof PhpParser\Node\Identifier) {
                return null;
            }

            $object_type = self::getHeldType($statements_analyzer, $context, $expr->var);

            if ($object_type === null) {
                return null;
            }

            $property_types = [];

            foreach ($object_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TNamedObject) {
                    $property_type = self::getDeclaredPropertyType(
                        $statements_analyzer,
                        $atomic_type->value,
                        $expr->name->name,
                    );

                    if ($property_type !== null) {
                        $property_types[] = $property_type;
                    }
                }
            }

            return $property_types ? Type::combineUnionTypeArray($property_types, $codebase) : null;
        }

        if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($expr->dim === null) {
                return null;
            }

            $array_type = self::getHeldType($statements_analyzer, $context, $expr->var);

            if ($array_type === null) {
                return null;
            }

            $value_types = [];

            foreach ($array_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TKeyedArray) {
                    $value_types[] = $atomic_type->getGenericValueType();
                } elseif ($atomic_type instanceof TArray) {
                    $value_types[] = $atomic_type->type_params[1];
                }
            }

            return $value_types ? Type::combineUnionTypeArray($value_types, $codebase) : null;
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getDeclaredPropertyType(
        StatementsAnalyzer $statements_analyzer,
        string $fq_class_name,
        string $property_name,
    ): ?Union {
        $storage_provider = $statements_analyzer->getCodebase()->classlike_storage_provider;

        if (!$storage_provider->has($fq_class_name)) {
            return null;
        }

        $declaring_class = $storage_provider->get($fq_class_name)->declaring_property_ids[$property_name] ?? null;

        if ($declaring_class === null || !$storage_provider->has($declaring_class)) {
            return null;
        }

        return $storage_provider->get($declaring_class)->properties[$property_name]->type ?? null;
    }

    /**
     * Whether a value of the type may have a destructor
     *
     * @psalm-mutation-free
     */
    public static function hasDestructor(Codebase $codebase, Union $type): bool
    {
        return array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TNamedObject
                && self::getDestructorId($codebase, $atomic_type->value) !== null,
        );
    }

    /**
     * Whether the function-like creates objects that it may destroy too
     */
    public static function recordCreation(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): void
    {
        $source = $statements_analyzer->getSource();
        $type = $source instanceof FunctionLikeAnalyzer ? $statements_analyzer->node_data->getType($expr) : null;

        if ($source instanceof FunctionLikeAnalyzer
            && $type !== null
            && self::hasDestructor($statements_analyzer->getCodebase(), $type)
            && (!$expr instanceof PhpParser\Node\Expr\FuncCall && !$expr instanceof PhpParser\Node\Expr\StaticCall
                || self::givesNewObject($statements_analyzer, $expr))
        ) {
            $source->created_object_types[spl_object_id($expr)] = $type;
        }
    }

    /**
     * Whether an object a call gives back is new: the call is given none, and can't get at any
     */
    private static function givesNewObject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall|PhpParser\Node\Expr\StaticCall $call,
    ): bool {
        return !$call->isFirstClassCallable()
            && !$call->name instanceof PhpParser\Node\Expr
            && !self::isCalledOnThis($statements_analyzer, $call)
            && ((NewAnalyzer::getCalleeCapabilities($call) ?? Capabilities::ALL)
                & (Capabilities::READ_PROPS | Capabilities::READ_GLOBALS | Capabilities::WRITE_PROPS
                    | Capabilities::WRITE_THIS_PROPS | Capabilities::WRITE_GLOBALS | Capabilities::WRITE_REFS)) === 0
            && array_all(
                $call->getArgs(),
                static fn(PhpParser\Node\Arg $arg): bool
                    => ($type = $statements_analyzer->node_data->getType($arg->value)) !== null
                        && DestroyedObjectFinder::holdsNoObject($type),
            );
    }

    /**
     * Whether a static call may be one of a parent method, which is called on `$this`
     *
     * @psalm-capabilities read-props
     */
    private static function isCalledOnThis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall|PhpParser\Node\Expr\StaticCall $call,
    ): bool {
        return $call instanceof PhpParser\Node\Expr\StaticCall
            && !$statements_analyzer->isStatic()
            && $call->class instanceof PhpParser\Node\Name
            && in_array(strtolower($call->class->toString()), ['parent', 'self', 'static'], true);
    }

    /**
     * Charges the destructors of the objects created in a function-like body that don't leave it (see
     * DestroyedObjectFinder): they die when it ends at the latest.
     *
     * @param list<PhpParser\Node\Stmt> $stmts
     * @param array<PhpParser\Node\Param> $params
     * @param array<int, Union> $created_types
     */
    public static function chargeDroppedObjects(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $stmts,
        array $params,
        array $created_types,
    ): void {
        $destroyed = DestroyedObjectFinder::find($statements_analyzer, $stmts, $params, $created_types);

        foreach ($destroyed as [$expr, $type, $what]) {
            self::chargeDestruction($statements_analyzer, $context, $type, $what, $expr);
        }
    }
}

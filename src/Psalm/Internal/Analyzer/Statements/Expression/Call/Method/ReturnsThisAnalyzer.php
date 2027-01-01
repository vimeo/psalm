<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\ThisReturnVisitor;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_diff;
use function strtolower;

/**
 * Which expressions are the caller's own `$this`, as the calls giving it back are
 *
 * @internal
 */
final class ReturnsThisAnalyzer
{
    /** Set on a method call that gives back the caller's own `$this` */
    private const RETURNS_THIS = 'returns_this';

    /** Set on a first-class callable of a method that gives back the caller's own `$this` when called */
    private const CALLABLE_RETURNS_THIS = 'callable_returns_this';

    /**
     * Set on a call on the caller's own `$this` of a method with `$this` as a member of its return type, as `?$this`.
     * Callers don't treat the result as their receiver.
     */
    public const RETURNS_THIS_MEMBER = 'returns_this_member';

    /** Stands for the receiver in a conditional return type with a `$this` branch */
    public const RECEIVER_TEMPLATE = 'TPsalmReceiver';

    /** Stands in for a template that a conditional return type gives back as it is */
    private const RETURNED_TEMPLATE = 'returned ';

    /** @psalm-capabilities read-props */
    public static function isThis(Expr $var): bool
    {
        return $var instanceof Expr\Variable && $var->name === 'this';
    }

    /**
     * Whether the receiver is the caller's own `$this`: `$this` itself, a call on it of a method
     * returning its receiver, as in the fluent chain `$this->a()->b()`, a call giving back its argument
     * that is one of those, as `tap($this, $callback)` does, or a ternary or `match` whose every branch
     * is one of those or throws.
     *
     * @psalm-capabilities read-props
     */
    public static function isReceiverThis(Expr $var): bool
    {
        if ($var instanceof Expr\Ternary) {
            return self::isReceiverThisOrThrow($var->if ?? $var->cond)
                && self::isReceiverThisOrThrow($var->else);
        }

        if ($var instanceof Expr\Match_) {
            foreach ($var->arms as $arm) {
                if (!self::isReceiverThisOrThrow($arm->body)) {
                    return false;
                }
            }

            return true;
        }

        return self::isThis($var)
            || (($var instanceof Expr\MethodCall || $var instanceof Expr\StaticCall || $var instanceof Expr\FuncCall)
                && $var->getAttribute(self::RETURNS_THIS, false) === true);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isReceiverThisOrThrow(Expr $var): bool
    {
        return $var instanceof Expr\Throw_ || self::isReceiverThis($var);
    }

    /**
     * A first-class callable of a method returning its receiver, taken on the caller's own `$this`, gives it back
     */
    public static function markCallableReturningThis(
        Codebase $codebase,
        Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        ?MethodStorage $method_storage,
    ): void {
        // with a receiver of several types, only if every method does
        $stmt->setAttribute(
            self::CALLABLE_RETURNS_THIS,
            $stmt->getAttribute(self::CALLABLE_RETURNS_THIS, true) === true
                && $method_storage !== null
                && ReturnAnalyzer::mustReturnThis($codebase, $method_storage, $method_id)
                && self::isReceiverThis($stmt->var),
        );
    }

    /**
     * A function call giving back its argument that is `$this` gives back the caller's own `$this`
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function markFuncCallReturningThis(
        Codebase $codebase,
        Expr\FuncCall $stmt,
        ?FunctionLikeStorage $storage,
        array $args,
        TemplateResult $template_result,
    ): void {
        $stmt->setAttribute(
            self::RETURNS_THIS,
            $storage !== null
                && !$stmt->isFirstClassCallable()
                && self::returnsThisArgument($codebase, $storage, $args, $template_result),
        );
    }

    /**
     * Whether a call gives back its argument that is the caller's own `$this`, as `tap($this, $callback)`
     * does: the callee returns a template of its own that only parameters given `$this` provide values of.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function returnsThisArgument(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        array $args,
        ?TemplateResult $template_result,
    ): bool {
        $return_type = $storage->return_type;

        if ($return_type === null || $storage->template_types === null) {
            return false;
        }

        // only an argument that is `$this` can give `$this` back: check that before resolving a conditional return type
        $has_this_arg = false;

        foreach ($args as $arg) {
            if (self::isReceiverThis($arg->value)
                || (($arg->value instanceof Expr\ArrowFunction || $arg->value instanceof Expr\Closure)
                    && !$arg->value->static)
                || $arg->value->getAttribute(self::CALLABLE_RETURNS_THIS, false) === true
            ) {
                $has_this_arg = true;

                break;
            }
        }

        if (!$has_this_arg) {
            return false;
        }

        $return_template = $return_type->isSingleAtomic() ? $return_type->getSingleAtomic() : null;

        // `($callback is null ? Proxy<T> : T)`: the branch the arguments select
        if ($template_result !== null && $return_template instanceof TConditional) {
            [$if_template, $if_type] = self::markReturnedTemplate($return_template->if_type, 'if');
            [$else_template, $else_type] = self::markReturnedTemplate($return_template->else_type, 'else');

            $selected_type = TemplateInferredTypeReplacer::replace(
                new Union([$return_template->setTypes(null, null, $if_type, $else_type)]),
                clone $template_result,
                $codebase,
            );
            $selected_type = $selected_type->isSingleAtomic() ? $selected_type->getSingleAtomic() : null;

            $return_template = match ($selected_type instanceof TTemplateParam ? $selected_type->param_name : null) {
                self::RETURNED_TEMPLATE . 'if' => $if_template,
                self::RETURNED_TEMPLATE . 'else' => $else_template,
                default => null,
            };
        }

        if (!$return_template instanceof TTemplateParam
            || !isset($storage->template_types[$return_template->param_name][$return_template->defining_class])
        ) {
            return false;
        }

        $param_args = [];

        foreach ($args as $offset => $arg) {
            if ($arg->unpack) {
                return false;
            }

            $param_offset = ArgumentsAnalyzer::getParamOffsetOfArg($storage->params, $arg, $offset);

            if ($param_offset !== null) {
                $param_args[$param_offset][] = $arg->value;
            }
        }

        $binds_template = false;

        foreach ($storage->params as $offset => $param) {
            if ($param->type === null) {
                continue;
            }

            if (self::isTemplate($param->type, $return_template)) {
                // a parameter left to its default would give that default back
                if (!isset($param_args[$offset])) {
                    return false;
                }

                foreach ($param_args[$offset] as $arg_value) {
                    if (!self::isReceiverThis($arg_value)) {
                        return false;
                    }
                }

                $binds_template = true;

                continue;
            }

            // a callable returning the template, as in `@param callable(): R $callback`, provides what it returns,
            // whatever the callee passes it
            if (self::isTemplateReturningCallable($param->type, $return_template)) {
                if (!isset($param_args[$offset])) {
                    return false;
                }

                foreach ($param_args[$offset] as $arg_value) {
                    if (!self::callableReturnsThis($arg_value)) {
                        return false;
                    }
                }

                $binds_template = true;

                continue;
            }

            if (self::providesTemplate($param->type, $return_template)) {
                return false;
            }
        }

        return $binds_template;
    }

    /**
     * Whether a callable of this type returns values of the template
     *
     * @psalm-capabilities read-props
     */
    private static function isTemplateReturningCallable(Union $type, TTemplateParam $template): bool
    {
        if (!$type->isSingleAtomic()) {
            return false;
        }

        $callable = $type->getSingleAtomic();

        return ($callable instanceof TCallable || $callable instanceof TClosure)
            && $callable->return_type !== null
            && self::isTemplate($callable->return_type, $template)
            && !self::callableParamsProvideTemplate($callable, $template);
    }

    /**
     * Whether a callable can hand the callee values of the template through its parameters: by reference, or inside
     * another type
     *
     * @psalm-capabilities read-props
     */
    private static function callableParamsProvideTemplate(TCallable|TClosure $callable, TTemplateParam $template): bool
    {
        foreach ($callable->params ?? [] as $callable_param) {
            if ($callable_param->type
                && (($callable_param->flags & FunctionLikeParameter::BY_REF) !== 0 || !self::isTemplate($callable_param->type, $template))
                && self::containsTemplate($callable_param->type, $template)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether calling the closure or the first-class callable gives back the caller's own `$this`
     */
    private static function callableReturnsThis(Expr $callable): bool
    {
        if ($callable instanceof Expr\ArrowFunction) {
            return self::isReceiverThis($callable->expr);
        }

        // a closure that may end without a return gives back null
        if ($callable instanceof Expr\Closure) {
            return !array_diff(
                ScopeAnalyzer::getControlActions($callable->stmts, null, [], false),
                [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_RETURN],
            )
                && ThisReturnVisitor::returnsOnlyThis($callable->stmts, self::isReceiverThis(...));
        }

        return $callable instanceof Expr\MethodCall
            && $callable->getAttribute(self::CALLABLE_RETURNS_THIS, false) === true;
    }

    /**
     * Whether the arguments of a call select a `$this` branch of the conditional return type of the method
     */
    private static function selectsThisBranch(
        Codebase $codebase,
        MethodStorage $storage,
        MethodIdentifier $method_id,
        ?TemplateResult $template_result,
    ): bool {
        // a method without a docblock return type returns what the method documenting it declares
        if (($storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) === 0
            && ($appearing_method_id = $codebase->methods->getAppearingMethodId($method_id)) !== null
        ) {
            $documenting_method_id = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)
                ->documenting_method_ids[$appearing_method_id->method_name] ?? null;

            if ($documenting_method_id !== null) {
                $storage = $codebase->methods->getStorage($documenting_method_id);
            }
        }

        $conditional_this_return_type = $storage->method_details?->conditional_this_return_type;

        // the method only has to return its receiver for an object no other branch accepts
        if ($template_result === null
            || $conditional_this_return_type === null
            || UnionTypeComparator::isContainedBy(
                $codebase,
                new Union([new TNamedObject($method_id->fq_class_name, true)]),
                ReturnAnalyzer::getOtherThanThisBranches($codebase, $conditional_this_return_type, $method_id),
            )
        ) {
            return false;
        }

        $selected_type = TemplateInferredTypeReplacer::replace(
            $conditional_this_return_type,
            clone $template_result,
            $codebase,
        );

        if (!$selected_type->isSingleAtomic()) {
            return false;
        }

        $selected_type = $selected_type->getSingleAtomic();

        return $selected_type instanceof TTemplateParam && $selected_type->param_name === self::RECEIVER_TEMPLATE;
    }

    /**
     * Whether a value of a parameter of this type can hand the callee values of the template
     *
     * @psalm-capabilities read-props
     */
    private static function providesTemplate(Union $type, TTemplateParam $template): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam && !self::isTemplate(new Union([$atomic]), $template)) {
                // a parameter of a conditional return type is a template of its own, of the parameter's type
                if (self::providesTemplate($atomic->as, $template)) {
                    return true;
                }
            } elseif ($atomic instanceof TCallable || $atomic instanceof TClosure) {
                // a callable taking the template receives values from the callee, it does not provide any
                if (($atomic->return_type && self::containsTemplate($atomic->return_type, $template))
                    || self::callableParamsProvideTemplate($atomic, $template)
                ) {
                    return true;
                }
            } elseif (self::containsTemplate($atomic, $template)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A branch of a conditional return type that is a template, renamed so resolving the condition keeps it
     *
     * @return array{?TTemplateParam, Union}
     * @psalm-pure
     */
    private static function markReturnedTemplate(Union $branch, string $name): array
    {
        $template = $branch->isSingleAtomic() ? $branch->getSingleAtomic() : null;

        if (!$template instanceof TTemplateParam) {
            return [null, $branch];
        }

        return [
            $template,
            new Union([new TTemplateParam(self::RETURNED_TEMPLATE . $name, $template->as, $template->defining_class)]),
        ];
    }

    /** @psalm-pure */
    private static function isTemplate(Union $type, TTemplateParam $template): bool
    {
        if (!$type->isSingleAtomic()) {
            return false;
        }

        $atomic = $type->getSingleAtomic();

        return $atomic instanceof TTemplateParam
            && $atomic->param_name === $template->param_name
            && $atomic->defining_class === $template->defining_class;
    }

    /** @psalm-pure */
    private static function containsTemplate(TypeNode $type, TTemplateParam $template): bool
    {
        $collector = new TemplateTypeCollector(true);
        $collector->traverse($type);

        foreach ($collector->getTemplateTypes() as $template_type) {
            if ($template_type->param_name === $template->param_name
                && $template_type->defining_class === $template->defining_class
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes of a trait are analyzed once per class that uses it: forget what an earlier analysis recorded
     */
    public static function resetReturnsThis(Expr\MethodCall|Expr\StaticCall $stmt): void
    {
        if (!$stmt->hasAttribute(self::RETURNS_THIS) && !$stmt->hasAttribute(self::CALLABLE_RETURNS_THIS)) {
            return;
        }

        $attributes = $stmt->getAttributes();
        unset(
            $attributes[self::RETURNS_THIS],
            $attributes[self::RETURNS_THIS_MEMBER],
            $attributes[self::CALLABLE_RETURNS_THIS],
        );
        $stmt->setAttributes($attributes);
    }

    /**
     * A static call forwarded to a call of the method on `$this` returns what that call does
     */
    public static function forwardReturnsThis(Expr\MethodCall $forwarded_call, Expr\StaticCall $stmt): void
    {
        $stmt->setAttribute(self::RETURNS_THIS, $forwarded_call->getAttribute(self::RETURNS_THIS, false) === true);
        $stmt->setAttribute(self::RETURNS_THIS_MEMBER, $forwarded_call->getAttribute(self::RETURNS_THIS_MEMBER));
    }

    /**
     * A call of a method returning its receiver, on the caller's own `$this` or on `parent::`, gives back that
     * `$this`, as does a call giving back its argument that is `$this`
     */
    public static function markCallReturningThis(
        Codebase $codebase,
        Expr\MethodCall|Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ?TemplateResult $template_result,
    ): void {
        $is_on_this = $stmt instanceof Expr\MethodCall
            ? self::isReceiverThis($stmt->var)
            : $stmt->class instanceof PhpParser\Node\Name && strtolower($stmt->class->toString()) === 'parent';

        // with a receiver of several types, the call gives back `$this` only if every method called does
        $stmt->setAttribute(
            self::RETURNS_THIS,
            $stmt->getAttribute(self::RETURNS_THIS, true) === true
                && !$stmt->isFirstClassCallable()
                && (($is_on_this
                        && (ReturnAnalyzer::mustReturnThis($codebase, $method_storage, $method_id)
                            || self::selectsThisBranch($codebase, $method_storage, $method_id, $template_result)))
                    || self::returnsThisArgument($codebase, $method_storage, $stmt->getArgs(), $template_result)),
        );

        $stmt->setAttribute(
            self::RETURNS_THIS_MEMBER,
            $stmt->getAttribute(self::RETURNS_THIS_MEMBER, true) === true
                && $is_on_this
                && ReturnAnalyzer::findThisMemberStorage($codebase, $method_storage, $method_id) !== null,
        );
    }

    /**
     * Whether the call is on the caller's own `$this`, and gives it back for the types of the receiver analysed so far
     *
     * @psalm-capabilities read-props
     */
    public static function mayReturnThis(Expr\MethodCall $stmt): bool
    {
        return $stmt->getAttribute(self::RETURNS_THIS, true) === true && self::isReceiverThis($stmt->var);
    }

    public static function markReturningThis(Expr\MethodCall $stmt): void
    {
        $stmt->setAttribute(self::RETURNS_THIS, true);
    }
}

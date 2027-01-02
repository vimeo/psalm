<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundInference;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_keys;
use function array_replace_recursive;
use function array_slice;
use function count;
use function is_string;
use function str_contains;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class HighOrderFunctionArgHandler
{
    /** The type an argument had before enhanceCallableArgType() replaced it with its callable form */
    public const ORIGINAL_ARG_TYPE_ATTRIBUTE = 'high_order_original_arg_type';

    /**
     * Compiles TemplateResult for high-order function
     * by previous template args ($inferred_template_result).
     *
     * It's need for proper template replacement:
     *
     * ```
     * * template T
     * * return Closure(T): T
     * function id(): Closure { ... }
     *
     * * template A
     * * template B
     * *
     * * param list<A> $_items
     * * param callable(A): B $_ab
     * * return list<B>
     * function map(array $items, callable $ab): array { ... }
     *
     * // list<int>
     * $numbers = [1, 2, 3];
     *
     * $result = map($numbers, id());
     * // $result is list<int> because template T of id() was inferred by previous arg.
     * ```
     */
    public static function remapLowerBounds(
        StatementsAnalyzer $statements_analyzer,
        TemplateResult $inferred_template_result,
        HighOrderFunctionArgInfo $input_function,
        Union $container_function_type,
    ): TemplateResult {
        $input_function_template_result = $input_function->getTemplates();

        if ($input_function_template_result->template_types === []) {
            return $input_function_template_result;
        }

        // Try to infer container callable by $inferred_template_result. The callable is given to the call: what its
        // params take is read from the receiver (the bound of a `contravariant X`, not the `X`)
        $container_type = TemplateInferredTypeReplacer::replace(
            $container_function_type,
            $inferred_template_result->withStarPosition(true),
            $statements_analyzer->codebase,
        );

        // type variables in the container signature resolve to their
        // construction-site inference before they bind the input function's
        // own templates
        $container_type_resolver = new TypeVariableResolver($statements_analyzer->codebase);
        $container_type_resolver->traverse($container_type);

        // Traverse side by side 'container' params and 'input' params.
        // This maps 'input' templates to 'container' templates.
        //
        // Example:
        // 'input'     => Closure(C:Bar, D:Bar): array{C:Bar, D:Bar}
        // 'container' => Closure(int, string): array{int, string}
        //
        // $remapped_lower_bounds will be: [
        //     'C' => ['Bar' => [int]],
        //     'D' => ['Bar' => [string]]
        // ].
        foreach ($input_function->getFunctionType()->getAtomicTypes() as $input_atomic) {
            if (!$input_atomic instanceof TClosure && !$input_atomic instanceof TCallable) {
                continue;
            }

            foreach ($container_type->getAtomicTypes() as $container_atomic) {
                // a generic callable passes no type of its own: what it is called with is up to its caller
                if ((!$container_atomic instanceof TClosure && !$container_atomic instanceof TCallable)
                    || $container_atomic->templates !== null
                ) {
                    continue;
                }

                $container_params = $container_atomic->params ?? [];
                $last_container_param = $container_params === []
                    ? null
                    : $container_params[count($container_params) - 1];

                foreach ($input_atomic->params ?? [] as $offset => $input_param) {
                    // a variadic param takes every argument from its offset on, and a variadic one of the container
                    // passes one to every param from its offset on
                    if ($input_param->is_variadic) {
                        $passed_params = array_slice($container_params, $offset);
                    } elseif (isset($container_params[$offset])) {
                        $passed_params = [$container_params[$offset]];
                    } elseif ($last_container_param !== null && $last_container_param->is_variadic) {
                        $passed_params = [$last_container_param];
                    } else {
                        continue;
                    }

                    foreach ($passed_params as $passed_param) {
                        TemplateStandinTypeReplacer::fillTemplateResult(
                            $input_param->type ?? Type::getMixed(),
                            $input_function_template_result,
                            $statements_analyzer->codebase,
                            $statements_analyzer,
                            $passed_param->type,
                        );
                    }
                }
            }
        }

        // a template of the callable with a lower bound takes it too, as a call of the callable infers it
        return TemplateLowerBoundInference::preview(
            $statements_analyzer->getCodebase(),
            $input_function_template_result,
            $input_function->getCallableId(),
            of_callable: true,
        );
    }

    public static function enhanceCallableArgType(
        Context $context,
        PhpParser\Node\Expr $arg_expr,
        StatementsAnalyzer $statements_analyzer,
        HighOrderFunctionArgInfo $high_order_callable_info,
        TemplateResult $high_order_template_result,
    ): void {
        // Psalm can infer simple callable/closure.
        // But can't infer first-class-callable or high-order function.
        if ($high_order_callable_info->getType() === HighOrderFunctionArgInfo::TYPE_CALLABLE) {
            return;
        }

        $callable_id = $high_order_callable_info->getCallableId();
        if ($high_order_callable_info->getType() === HighOrderFunctionArgInfo::TYPE_STRING_CALLABLE
            && $callable_id !== null
            && str_contains($callable_id, '::')
        ) {
            // the method the string names is used, which its callable form no longer tells
            $statements_analyzer->codebase->methodExists(
                $callable_id,
                $context->calling_method_id,
                new CodeLocation($statements_analyzer, $arg_expr),
                $statements_analyzer,
                $statements_analyzer->getFilePath(),
                true,
                $context->insideUse(),
            );
        }

        // the callable form drives the template inference, but only the argument as written can be a string param's
        $original_type = $statements_analyzer->node_data->getType($arg_expr);

        if ($high_order_callable_info->is_analysed_alone) {
            self::addBoundsOfObject($statements_analyzer->codebase, $high_order_template_result, $original_type);
        }

        $callable_type = match (true) {
            // the closure of a method has the class templates of its object bound and `static` expanded
            $arg_expr instanceof PhpParser\Node\Expr\MethodCall,
            $arg_expr instanceof PhpParser\Node\Expr\StaticCall => $original_type,
            $arg_expr instanceof PhpParser\Node\Expr\New_ => self::withPurityOfObject(
                $statements_analyzer->codebase,
                $high_order_callable_info->getFunctionType(),
                $original_type,
            ),
            default => null,
        };

        $fully_inferred_callable_type = TemplateInferredTypeReplacer::replace(
            $callable_type ?? $high_order_callable_info->getFunctionType(),
            $high_order_template_result,
            $statements_analyzer->codebase,
        );

        // Some templates may not have been replaced.
        // They expansion makes error message better.
        $expanded = TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $fully_inferred_callable_type,
            $context->self,
            $context->self,
            $context->parent,
            true,
            true,
            false,
            false,
            true,
        );

        if ($original_type) {
            $arg_expr->setAttribute(self::ORIGINAL_ARG_TYPE_ATTRIBUTE, $original_type);
        }

        $statements_analyzer->node_data->setType($arg_expr, $expanded);
    }

    /**
     * The callable of a new object, with the purity the arguments of `new` bind: only the analysed object tells it
     */
    private static function withPurityOfObject(Codebase $codebase, Union $callable_type, ?Union $object_type): Union
    {
        $callable = $callable_type->getSingleAtomic();
        $invoke = $object_type?->isSingleAtomic()
            ? CallableTypeComparator::getCallableFromAtomic($codebase, $object_type->getSingleAtomic())
            : null;

        return $callable instanceof TCallable && $invoke !== null
            ? new Union([$callable->setPurity($invoke->purity)])
            : $callable_type;
    }

    /**
     * Binds the templates of the class of an object to its type arguments
     */
    private static function addBoundsOfObject(
        Codebase $codebase,
        TemplateResult $template_result,
        ?Union $object_type,
    ): void {
        $object = $object_type?->isSingleAtomic() ? $object_type->getSingleAtomic() : null;

        if (!$object instanceof TGenericObject) {
            return;
        }

        $class_template_types = $codebase->classlikes->getStorageFor($object->value)->template_types ?? [];

        foreach (array_keys($class_template_types) as $offset => $template_name) {
            foreach ($class_template_types[$template_name] as $defining_class => $_) {
                if (isset($object->type_params[$offset])) {
                    $template_result->lower_bounds[$template_name][$defining_class]
                        = [new TemplateBound($object->type_params[$offset])];
                }
            }
        }
    }

    public static function getCallableArgInfo(
        Context $context,
        PhpParser\Node\Expr $input_arg_expr,
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $container_param,
    ): ?HighOrderFunctionArgInfo {
        if (!self::isSupported($container_param)) {
            return null;
        }

        // only a closure is a Closure: a string naming a function, or an object, is not
        if ($container_param->type?->isSingleAtomic()
            && $container_param->type->getSingleAtomic() instanceof TClosure
            && !$input_arg_expr instanceof PhpParser\Node\Expr\FuncCall
            && !$input_arg_expr instanceof PhpParser\Node\Expr\MethodCall
            && !$input_arg_expr instanceof PhpParser\Node\Expr\StaticCall
        ) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        try {
            if ($input_arg_expr instanceof PhpParser\Node\Expr\FuncCall) {
                $function_id = strtolower((string) $input_arg_expr->name->getAttribute('resolvedName'));

                if (empty($function_id)) {
                    return null;
                }

                $dynamic_storage = !$input_arg_expr->isFirstClassCallable()
                    ? $codebase->functions->dynamic_storage_provider->getFunctionStorage(
                        $input_arg_expr,
                        $statements_analyzer,
                        $function_id,
                        $context,
                        new CodeLocation($statements_analyzer, $input_arg_expr),
                    )
                    : null;

                $storage = $dynamic_storage ?? $codebase->functions->getStorage($statements_analyzer, $function_id);

                return HighOrderFunctionArgInfo::fromCall(
                    $input_arg_expr,
                    $storage,
                    $function_id,
                    $input_arg_expr->isFirstClassCallable()
                        ? self::getFunctionCapabilities($statements_analyzer, $function_id, $storage)
                        : null,
                );
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\MethodCall
                || $input_arg_expr instanceof PhpParser\Node\Expr\StaticCall
            ) {
                $method_id = self::getCalledMethodId($statements_analyzer, $context, $input_arg_expr);

                return $method_id !== null
                    ? HighOrderFunctionArgInfo::fromCall(
                        $input_arg_expr,
                        self::getMethodStorage($statements_analyzer, $method_id),
                    )
                    : null;
            }

            if ($input_arg_expr instanceof PhpParser\Node\Scalar\String_) {
                return self::fromLiteralString(Type::getString($input_arg_expr->value), $statements_analyzer);
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\ConstFetch) {
                $constant = ConstFetchAnalyzer::getFetchedConstType($statements_analyzer, $input_arg_expr, $context);

                return self::fromLiteralString($constant, $statements_analyzer);
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\ClassConstFetch &&
                $input_arg_expr->name instanceof PhpParser\Node\Identifier
            ) {
                $class_name = self::getClassName($statements_analyzer, $context, $input_arg_expr->class);
                $storage = $class_name !== null ? $codebase->classlikes->getStorageFor($class_name) : null;

                $constant = $storage?->constants[$input_arg_expr->name->toString()] ?? null;

                return self::fromLiteralString($constant?->type, $statements_analyzer);
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\New_ &&
                $input_arg_expr->class instanceof PhpParser\Node\Name
            ) {
                $class_name = self::getClassName($statements_analyzer, $context, $input_arg_expr->class);
                $class_storage = $class_name !== null ? $codebase->classlikes->getStorageFor($class_name) : null;

                if (!$class_storage) {
                    return null;
                }

                $constructor_id = $codebase->methods->getDeclaringMethodId(
                    new MethodIdentifier($class_storage->name, '__construct'),
                );
                $inherits_constructor = $constructor_id !== null
                    && strtolower($constructor_id->fq_class_name) !== strtolower($class_storage->name);

                return self::fromMethod(
                    $statements_analyzer,
                    HighOrderFunctionArgInfo::TYPE_CLASS_CALLABLE,
                    new MethodIdentifier($class_storage->name, '__invoke'),
                    // `new static()` may be of a subclass
                    $input_arg_expr->class->toLowerString() !== 'static',
                    array_replace_recursive(
                        $class_storage->template_types ?? [],
                        $constructor_id !== null && !$inherits_constructor
                            ? $codebase->methods->getStorage($constructor_id)->template_types ?? []
                            : [],
                    ),
                    $inherits_constructor,
                );
            }
        } catch (UnexpectedValueException) {
            return null;
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private static function isSupported(FunctionLikeParameter $container_param): bool
    {
        if (!$container_param->type || !$container_param->type->hasCallableType()) {
            return false;
        }

        foreach ($container_param->type->getAtomicTypes() as $a) {
            // a callable without a signature infers nothing (no params is an empty array, not null), and a generic one
            // takes a generic argument as it is: no call infers the argument's templates
            if (($a instanceof TClosure || $a instanceof TCallable)
                && ($a->params === null || $a->templates !== null)
            ) {
                return false;
            }

            if ($a instanceof Type\Atomic\TCallableString ||
                ($a instanceof Type\Atomic\TKeyedArray && $a->is_callable)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a function may do. The storage of a native one doesn't tell it: the same rule direct calls follow
     *
     * @return CapabilitySet
     */
    private static function getFunctionCapabilities(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        FunctionLikeStorage $storage,
    ): int {
        if (!InternalCallMapHandler::inCallMap($function_id)) {
            return $storage->getWorstCaseCapabilities();
        }

        $codebase = $statements_analyzer->codebase;

        return $codebase->functions->getCallMapFunctionCapabilities(
            $statements_analyzer,
            $codebase,
            $function_id,
            null,
        );
    }

    private static function fromLiteralString(
        ?Union $constant,
        StatementsAnalyzer $statements_analyzer,
    ): ?HighOrderFunctionArgInfo {
        $literal = $constant?->isSingleAtomic() ? $constant->getSingleAtomic() : null;

        if (!$literal instanceof Type\Atomic\TLiteralString) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        $callable_id = CallableStringResolver::getId($codebase, $literal->value);

        if ($callable_id === null) {
            return null;
        }

        if (is_string($callable_id)) {
            // a native function has no storage before its first use
            if (!$codebase->functions->functionExists($statements_analyzer, $callable_id)) {
                return null;
            }

            $storage = $codebase->functions->getStorage($statements_analyzer, $callable_id);

            // which of its signatures is used depends on the callable expected
            if ($codebase->functions->hasSeveralSignatures($callable_id, $storage)) {
                return null;
            }

            return new HighOrderFunctionArgInfo(
                HighOrderFunctionArgInfo::TYPE_STRING_CALLABLE,
                new Union([
                    new TCallable(
                        $storage->params,
                        $storage->return_type,
                        self::getFunctionCapabilities($statements_analyzer, $callable_id, $storage),
                        callable_id: $callable_id,
                    ),
                ]),
                $storage->template_types ?? [],
                $callable_id,
            );
        }

        return self::fromMethod(
            $statements_analyzer,
            HighOrderFunctionArgInfo::TYPE_STRING_CALLABLE,
            $callable_id,
            true,
        );
    }

    /**
     * A method named by a string, or the `__invoke()` of a new object: its signature as the class it is called on has
     * it, with its own templates left for the call to infer
     *
     * @param HighOrderFunctionArgInfo::TYPE_* $type
     * @param bool $exact_static whether `static` is the class itself, not a subclass of it
     * @param array<string, array<string, Union>> $class_template_types those the arguments of `new` bind
     * @param bool $is_analysed_alone see HighOrderFunctionArgInfo::$is_analysed_alone
     */
    private static function fromMethod(
        StatementsAnalyzer $statements_analyzer,
        string $type,
        MethodIdentifier $method_id,
        bool $exact_static,
        array $class_template_types = [],
        bool $is_analysed_alone = false,
    ): ?HighOrderFunctionArgInfo {
        $codebase = $statements_analyzer->codebase;
        $storage = self::getMethodStorage($statements_analyzer, $method_id);

        $callable = CallableTypeComparator::getCallableFromMethodId(
            $codebase,
            $method_id,
            null,
            new TNamedObject($method_id->fq_class_name),
            $exact_static,
            true,
        );

        if ($callable === null) {
            return null;
        }

        return new HighOrderFunctionArgInfo(
            $type,
            new Union([$callable]),
            array_replace_recursive($storage->template_types ?? [], $class_template_types),
            strtolower((string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id)),
            $is_analysed_alone,
        );
    }

    /**
     * The method a call names, when its class is known before the call is analysed
     *
     * @psalm-capabilities read-props
     */
    private static function getCalledMethodId(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $call,
    ): ?MethodIdentifier {
        if (!$call->name instanceof PhpParser\Node\Identifier) {
            return null;
        }

        if ($call instanceof PhpParser\Node\Expr\StaticCall) {
            $class_name = self::getClassName($statements_analyzer, $context, $call->class);
        } else {
            $object_type = $call->var instanceof PhpParser\Node\Expr\Variable && is_string($call->var->name)
                ? ($context->vars_in_scope['$' . $call->var->name] ?? null)?->getSingleAtomic()
                : null;
            $class_name = $object_type instanceof TNamedObject ? $object_type->value : null;
        }

        return $class_name !== null
            ? new MethodIdentifier($class_name, strtolower($call->name->toString()))
            : null;
    }

    /**
     * The storage of the method, declared in the class or one it inherits it from; for a class that doesn't exist
     * (`'self::m'` too), getStorage() throws the UnexpectedValueException the caller catches
     *
     * @psalm-capabilities read-props
     */
    private static function getMethodStorage(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier $method_id,
    ): MethodStorage {
        $codebase = $statements_analyzer->codebase;
        $fq_class_name = $codebase->classlikes->getUnAliasedName($method_id->fq_class_name);
        $declaring_method_id = $codebase->classlike_storage_provider->has($fq_class_name)
            ? $codebase->methods->getDeclaringMethodId($method_id)
            : null;

        return $codebase->methods->getStorage($declaring_method_id ?? $method_id);
    }

    /**
     * The class a class name in the code stands for: `self` and `static` the class the code is in, `parent` its parent
     *
     * @psalm-capabilities read-props
     */
    private static function getClassName(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr|PhpParser\Node\Name $class,
    ): ?string {
        if (!$class instanceof PhpParser\Node\Name) {
            return null;
        }

        return CallableStringResolver::getClassInScope(
            $statements_analyzer->codebase,
            ClassLikeAnalyzer::getFQCLNFromNameObject($class, $statements_analyzer->getAliases()),
            $context->self,
        );
    }
}

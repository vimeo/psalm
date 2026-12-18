<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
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
use Psalm\Type\Union;
use UnexpectedValueException;

use function is_string;
use function ltrim;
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
        // Try to infer container callable by $inferred_template_result. The callable is given to the call: what its
        // params take is read from the receiver (the bound of a `contravariant X`, not the `X`)
        $container_type = TemplateInferredTypeReplacer::replace(
            $container_function_type,
            $inferred_template_result->withStarPosition(true),
            $statements_analyzer->getCodebase(),
        );

        // type variables in the container signature resolve to their
        // construction-site inference before they bind the input function's
        // own templates
        $container_type_resolver = new TypeVariableResolver($statements_analyzer->getCodebase());
        $container_type_resolver->traverse($container_type);

        $input_function_type = $input_function->getFunctionType();
        $input_function_template_result = $input_function->getTemplates();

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
        foreach ($input_function_type->getAtomicTypes() as $input_atomic) {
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

                foreach ($input_atomic->params ?? [] as $offset => $input_param) {
                    if (!isset($container_atomic->params[$offset])) {
                        continue;
                    }

                    TemplateStandinTypeReplacer::fillTemplateResult(
                        $input_param->type ?? Type::getMixed(),
                        $input_function_template_result,
                        $statements_analyzer->getCodebase(),
                        $statements_analyzer,
                        $container_atomic->params[$offset]->type,
                    );
                }
            }
        }

        return $input_function_template_result;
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
            $statements_analyzer->getCodebase()->methodExists(
                $callable_id,
                $context->calling_method_id,
                new CodeLocation($statements_analyzer->getSource(), $arg_expr),
                $statements_analyzer,
                $statements_analyzer->getFilePath(),
                true,
                $context->insideUse(),
            );
        }

        // the closure of a method has the class templates of its object bound and `static` expanded, unlike its storage
        $callable_type = $high_order_callable_info->getType() === HighOrderFunctionArgInfo::TYPE_FIRST_CLASS_CALLABLE
            && ($arg_expr instanceof PhpParser\Node\Expr\MethodCall
                || $arg_expr instanceof PhpParser\Node\Expr\StaticCall)
            ? $statements_analyzer->node_data->getType($arg_expr)
            : null;

        $fully_inferred_callable_type = TemplateInferredTypeReplacer::replace(
            $callable_type ?? $high_order_callable_info->getFunctionType(),
            $high_order_template_result,
            $statements_analyzer->getCodebase(),
        );

        // Some templates may not have been replaced.
        // They expansion makes error message better.
        $expanded = TypeExpander::expandUnion(
            $statements_analyzer->getCodebase(),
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

        // the callable form drives the template inference, but only the argument as written can be a string param's
        $original_type = $statements_analyzer->node_data->getType($arg_expr);

        if ($original_type) {
            $arg_expr->setAttribute(self::ORIGINAL_ARG_TYPE_ATTRIBUTE, $original_type);
        }

        $statements_analyzer->node_data->setType($arg_expr, $expanded);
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

        $codebase = $statements_analyzer->getCodebase();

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

                return new HighOrderFunctionArgInfo(
                    $input_arg_expr->isFirstClassCallable()
                        ? HighOrderFunctionArgInfo::TYPE_FIRST_CLASS_CALLABLE
                        : HighOrderFunctionArgInfo::TYPE_CALLABLE,
                    $storage,
                    callable_id: $function_id,
                    capabilities: $input_arg_expr->isFirstClassCallable()
                        ? self::getNativeCapabilities($statements_analyzer, $context, $function_id, $storage)
                        : null,
                );
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\MethodCall &&
                $input_arg_expr->var instanceof PhpParser\Node\Expr\Variable &&
                $input_arg_expr->name instanceof PhpParser\Node\Identifier &&
                is_string($input_arg_expr->var->name) &&
                isset($context->vars_in_scope['$' . $input_arg_expr->var->name])
            ) {
                $lhs_type = $context->vars_in_scope['$' . $input_arg_expr->var->name]->getSingleAtomic();

                if (!$lhs_type instanceof Type\Atomic\TNamedObject) {
                    return null;
                }

                $method_id = new MethodIdentifier(
                    $lhs_type->value,
                    strtolower((string)$input_arg_expr->name),
                );

                return new HighOrderFunctionArgInfo(
                    $input_arg_expr->isFirstClassCallable()
                        ? HighOrderFunctionArgInfo::TYPE_FIRST_CLASS_CALLABLE
                        : HighOrderFunctionArgInfo::TYPE_CALLABLE,
                    self::getMethodStorage($statements_analyzer, $method_id),
                );
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\StaticCall &&
                $input_arg_expr->name instanceof PhpParser\Node\Identifier
            ) {
                $class_name = self::getClassName($statements_analyzer, $context, $input_arg_expr->class);

                if ($class_name === null) {
                    return null;
                }

                $method_id = new MethodIdentifier($class_name, strtolower($input_arg_expr->name->toString()));

                return new HighOrderFunctionArgInfo(
                    $input_arg_expr->isFirstClassCallable()
                        ? HighOrderFunctionArgInfo::TYPE_FIRST_CLASS_CALLABLE
                        : HighOrderFunctionArgInfo::TYPE_CALLABLE,
                    self::getMethodStorage($statements_analyzer, $method_id),
                );
            }

            if ($input_arg_expr instanceof PhpParser\Node\Scalar\String_) {
                return self::fromLiteralString(Type::getString($input_arg_expr->value), $statements_analyzer, $context);
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\ConstFetch) {
                [$const_name, $is_fully_qualified] = ConstFetchAnalyzer::getFetchedConstName(
                    $statements_analyzer,
                    $input_arg_expr,
                );
                $constant = ConstFetchAnalyzer::getConstType(
                    $statements_analyzer,
                    $const_name,
                    $is_fully_qualified,
                    $context,
                );

                return null !== $constant
                    ? self::fromLiteralString($constant, $statements_analyzer, $context)
                    : null;
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\ClassConstFetch &&
                $input_arg_expr->name instanceof PhpParser\Node\Identifier
            ) {
                $class_name = self::getClassName($statements_analyzer, $context, $input_arg_expr->class);
                $storage = $class_name !== null ? $codebase->classlikes->getStorageFor($class_name) : null;

                $constant = null !== $storage
                    ? $storage->constants[$input_arg_expr->name->toString()] ?? null
                    : null;

                return null !== $constant && null !== $constant->type
                    ? self::fromLiteralString($constant->type, $statements_analyzer, $context)
                    : null;
            }

            if ($input_arg_expr instanceof PhpParser\Node\Expr\New_ &&
                $input_arg_expr->class instanceof PhpParser\Node\Name
            ) {
                $class_name = self::getClassName($statements_analyzer, $context, $input_arg_expr->class);
                $class_storage = $class_name !== null ? $codebase->classlikes->getStorageFor($class_name) : null;

                if (!$class_storage) {
                    return null;
                }

                $invoke_id = $codebase->methods->getDeclaringMethodId(
                    new MethodIdentifier($class_storage->name, '__invoke'),
                );

                if ($invoke_id === null) {
                    return null;
                }

                return new HighOrderFunctionArgInfo(
                    HighOrderFunctionArgInfo::TYPE_CLASS_CALLABLE,
                    $codebase->methods->getStorage($invoke_id),
                    $class_storage,
                    strtolower((string) $invoke_id),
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
            // must check null explicitly, since no params (empty array) would not be handled correctly otherwise
            if (($a instanceof TClosure || $a instanceof TCallable) && $a->params === null) {
                return false;
            }

            // a generic callable takes a generic argument as it is: no call infers the argument's templates
            if (($a instanceof TClosure || $a instanceof TCallable) && $a->templates !== null) {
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
     * What a native function may do, which its storage doesn't tell: the same rule direct calls follow
     *
     * @return CapabilitySet|null null for another function, or one whose purity comes from its templates
     */
    private static function getNativeCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $function_id,
        FunctionLikeStorage $storage,
    ): ?int {
        if ($storage->purity_from_templates !== [] || !InternalCallMapHandler::inCallMap($function_id)) {
            return null;
        }

        $codebase = $statements_analyzer->getCodebase();

        return $codebase->functions->getCallMapFunctionCapabilities(
            $statements_analyzer,
            $context,
            $codebase,
            $function_id,
            null,
        );
    }

    private static function fromLiteralString(
        Union $constant,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): ?HighOrderFunctionArgInfo {
        $literal = $constant->isSingleAtomic() ? $constant->getSingleAtomic() : null;

        if (!$literal instanceof Type\Atomic\TLiteralString || empty($literal->value)) {
            return null;
        }

        $codebase = $statements_analyzer->getCodebase();

        if (!str_contains($literal->value, '::')) {
            $function_id = strtolower(ltrim($literal->value, '\\'));

            if ($function_id === '') {
                return null;
            }

            // like a call of the function: see FunctionCallAnalyzer
            $codebase->addReferenceToFunction($function_id, $context, $statements_analyzer->getFilePath());

            // a native function has no storage before its first use
            if (!$codebase->functions->functionExists($statements_analyzer, $function_id)) {
                return null;
            }

            $storage = $codebase->functions->getStorage($statements_analyzer, $function_id);

            // which of its signatures is used depends on the callable expected
            if ($codebase->functions->hasSeveralSignatures($function_id, $storage)) {
                return null;
            }

            return new HighOrderFunctionArgInfo(
                HighOrderFunctionArgInfo::TYPE_STRING_CALLABLE,
                $storage,
                callable_id: $function_id,
                capabilities: self::getNativeCapabilities($statements_analyzer, $context, $function_id, $storage),
            );
        }

        $method_id = MethodIdentifier::wrap($literal->value);

        return new HighOrderFunctionArgInfo(
            HighOrderFunctionArgInfo::TYPE_STRING_CALLABLE,
            self::getMethodStorage($statements_analyzer, $method_id),
            callable_id: strtolower((string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id)),
        );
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
        $codebase = $statements_analyzer->getCodebase();
        $fq_class_name = $codebase->classlikes->getUnAliasedName($method_id->fq_class_name);
        $declaring_method_id = $codebase->classlike_storage_provider->has($fq_class_name)
            ? $codebase->methods->getDeclaringMethodId($method_id)
            : null;

        return $codebase->methods->getStorage($declaring_method_id ?? $method_id);
    }

    /**
     * The class a class name in the code stands for: `self` and `static` the class the code is in, `parent` its parent
     */
    private static function getClassName(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr|PhpParser\Node\Name $class,
    ): ?string {
        if (!$class instanceof PhpParser\Node\Name) {
            return null;
        }

        $class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($class, $statements_analyzer->getAliases());

        return match (strtolower($class_name)) {
            'self', 'static' => $context->self,
            'parent' => $context->self !== null
                ? $statements_analyzer->getCodebase()->classlikes->getStorageFor($context->self)?->parent_class
                : null,
            default => $class_name,
        };
    }
}

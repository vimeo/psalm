<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MagicCallTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualArrayItem;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_map;
use function array_merge;
use function count;

/**
 * @internal
 */
final class MissingMethodCallHandler
{
    /**
     * The pseudo method with `static` in its params, and in the bounds of the templates of its conditional return
     * type, resolved to the object it is called on; also in its return type unless that stays the caller's (a mixin)
     */
    public static function resolveStaticInParams(
        Codebase $codebase,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $defining_class_storage,
        Atomic\TNamedObject $static_type,
        bool $final,
        bool $resolve_return_type = true,
    ): MethodStorage {
        $expand = static fn(Union $type): Union => TypeExpander::expandUnion(
            $codebase,
            $type,
            $defining_class_storage->name,
            $static_type,
            $defining_class_storage->parent_class,
            true,
            false,
            $final,
        );

        $resolved_storage = clone $pseudo_method_storage;

        $resolved_storage->setParams(array_map(
            static fn(FunctionLikeParameter $param): FunctionLikeParameter => $param->type !== null
                ? $param->setType($expand($param->type))
                : $param,
            $resolved_storage->params,
        ));

        if ($resolved_storage->return_type !== null) {
            $resolved_storage->return_type = $resolve_return_type
                ? $expand($resolved_storage->return_type)
                : self::expandConditionsOfReturnType(
                    $resolved_storage->return_type,
                    $expand,
                    static fn(Union $condition): bool => TypeExpander::hasLateStaticConstant(
                        $codebase,
                        $condition,
                        $defining_class_storage->name,
                        $static_type,
                        $final,
                    ),
                );
        }

        if ($resolved_storage->template_types !== null) {
            $resolved_storage->template_types = array_map(
                static fn(array $bounds): array => array_map($expand, $bounds),
                $resolved_storage->template_types,
            );
        }

        return $resolved_storage;
    }

    /**
     * What a conditional return type tests is about the params, its results stay as written
     *
     * @psalm-capabilities read-props
     * @param Closure[_](Union): Union $expand
     * @param Closure[_](Union): bool $is_widened whether $expand widens the condition
     */
    private static function expandConditionsOfReturnType(Union $type, Closure $expand, Closure $is_widened): Union
    {
        $atomics = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional) {
                if ($is_widened($atomic->conditional_type)) {
                    $atomic = $atomic->setIsConditionWidened();
                }

                $atomic = $atomic->setTypes(
                    $expand($atomic->as_type),
                    $expand($atomic->conditional_type),
                    self::expandConditionsOfReturnType($atomic->if_type, $expand, $is_widened),
                    self::expandConditionsOfReturnType($atomic->else_type, $expand, $is_widened),
                );
            }

            $atomics[] = $atomic;
        }

        return $type->setTypes($atomics);
    }

    /**
     * @param array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null $mixin
     *     the mixin, bound for the receiver, whose `@method` the call goes to
     * @param bool $return_type_provider_asked whether the return type provider of the class was asked already, for
     *     $provided_return_type
     * @param ?MethodIdentifier $forwarded_method_id the method of a mixin __call() forwards the call of the `@method`
     *     of the class to
     */
    public static function handleMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        ?Union $all_intersection_return_type,
        AtomicMethodCallAnalysisResult $result,
        ?Atomic $lhs_type_part,
        ?string $lhs_var_id,
        ?array $mixin,
        ?Union $provided_return_type = null,
        bool $return_type_provider_asked = false,
        bool $runs_on_mixin = false,
        ?MethodIdentifier $forwarded_method_id = null,
    ): ?AtomicCallContext {
        $fq_class_name = $method_id->fq_class_name;
        $method_name_lc = $method_id->method_name;

        $pseudo_method_class_storage = $mixin['storage'] ?? $class_storage;
        $mixin_type = $mixin['type'] ?? null;

        if ($stmt->isFirstClassCallable()) {
            self::handleFirstClassCallable(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $class_storage,
                $pseudo_method_class_storage,
                $context,
                $config,
                $result,
                $lhs_type_part,
                $mixin_type,
            );

            return null;
        }

        $result->magic_call_classes[(string) $method_id] = $fq_class_name;

        $found_method_and_class_storage = self::findPseudoMethodAndClassStorages(
            $codebase,
            $pseudo_method_class_storage,
            $method_name_lc,
        );

        // Merged before the return type provider short-circuit, which would skip it otherwise
        if ($found_method_and_class_storage && !$context->isSuppressingExceptions($statements_analyzer)) {
            $context->mergeFunctionExceptions(
                $found_method_and_class_storage[0],
                new CodeLocation($statements_analyzer->getSource(), $stmt->name),
                $statements_analyzer->getCodebase(),
            );
        }

        if ($return_type_provider_asked || $codebase->methods->return_type_provider->has($fq_class_name)) {
            $return_type_candidate = $return_type_provider_asked
                ? $provided_return_type
                : $codebase->methods->return_type_provider->getReturnType(
                    $statements_analyzer,
                    $method_id->fq_class_name,
                    $method_id->method_name,
                    $stmt,
                    $context,
                    new CodeLocation($statements_analyzer->getSource(), $stmt->name),
                    $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null,
                );

            if ($return_type_candidate) {
                if ($all_intersection_return_type) {
                    $return_type_candidate = Type::intersectUnionTypes(
                        $all_intersection_return_type,
                        $return_type_candidate,
                        $codebase,
                    ) ?? Type::getMixed();
                }

                $result->return_type = Type::combineUnionTypes(
                    $return_type_candidate,
                    $result->return_type,
                    $codebase,
                );

                $result->has_valid_method_call_type = true;
                $result->existent_method_ids[$method_id->__toString()] = true;

                $selected_pseudo_method_storage = self::checkMagicCallArgs(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $method_id,
                    $context,
                    $found_method_and_class_storage !== null
                        ? static fn(): MethodStorage => self::analyzePseudoMethodArgs(
                            $statements_analyzer,
                            $codebase,
                            $stmt,
                            $method_id,
                            $context,
                            $class_storage,
                            $pseudo_method_class_storage,
                            $found_method_and_class_storage[0],
                            $found_method_and_class_storage[1],
                            $lhs_type_part,
                            $mixin_type,
                        )[0]
                        : null,
                );

                if ($forwarded_method_id !== null && $found_method_and_class_storage !== null) {
                    $result->forwarded_call_nodes += MagicCallTaints::taintForwardedCall(
                        $statements_analyzer,
                        $stmt,
                        $forwarded_method_id,
                        $selected_pseudo_method_storage ?? $found_method_and_class_storage[0],
                    );
                }

                $call_template_params = ClassTemplateParamCollector::addMagicCallParams(
                    $codebase,
                    [],
                    $class_storage,
                    $lhs_type_part,
                    $lhs_var_id === '$this',
                );

                self::analyzeMagicCallPurity(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $lhs_var_id,
                    $class_storage->name . '::' . $method_id->method_name,
                    $method_id,
                    [],
                    $class_storage,
                    $context,
                    $config,
                    $result,
                    new TemplateResult([], $call_template_params),
                    $call_template_params,
                    [],
                    $runs_on_mixin,
                );

                return null;
            }
        }

        if ($found_method_and_class_storage) {
            $result->has_valid_method_call_type = true;
            $result->existent_method_ids[$method_id->__toString()] = true;

            [$pseudo_method_storage, $defining_class_storage] = $found_method_and_class_storage;

            [$pseudo_method_storage, $template_result, $found_generic_params] = self::analyzePseudoMethodArgs(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $context,
                $class_storage,
                $pseudo_method_class_storage,
                $pseudo_method_storage,
                $defining_class_storage,
                $lhs_type_part,
                $mixin_type,
            );

            if ($forwarded_method_id !== null) {
                $result->forwarded_call_nodes += MagicCallTaints::taintForwardedCall(
                    $statements_analyzer,
                    $stmt,
                    $forwarded_method_id,
                    $pseudo_method_storage,
                );
            }

            self::analyzePseudoMethodPurity(
                $statements_analyzer,
                $codebase,
                $stmt,
                $lhs_var_id,
                $method_id,
                $pseudo_method_storage,
                $class_storage,
                $context,
                $config,
                $result,
                $template_result,
                ClassTemplateParamCollector::addMagicCallParams(
                    $codebase,
                    $found_generic_params,
                    $class_storage,
                    $lhs_type_part,
                    $lhs_var_id === '$this',
                ),
                $runs_on_mixin,
            );

            if ($pseudo_method_storage->return_type) {
                $return_type_candidate = MethodCallReturnTypeFetcher::replaceTemplateTypes(
                    $pseudo_method_storage->return_type,
                    $template_result,
                    $method_id,
                    count($stmt->getArgs()),
                    $codebase,
                );

                $return_type_candidate = TypeExpander::expandUnion(
                    $codebase,
                    $return_type_candidate,
                    $defining_class_storage->name,
                    $lhs_type_part instanceof Atomic\TNamedObject ? $lhs_type_part : $fq_class_name,
                    $defining_class_storage->parent_class,
                    true,
                    false,
                    MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $lhs_type_part),
                );

                if ($all_intersection_return_type) {
                    $return_type_candidate = Type::intersectUnionTypes(
                        $all_intersection_return_type,
                        $return_type_candidate,
                        $codebase,
                    ) ?? Type::getMixed();
                }

                $result->return_type = Type::combineUnionTypes(
                    $return_type_candidate,
                    $result->return_type,
                    $codebase,
                );

                return null;
            }
        } elseif ($all_intersection_return_type === null && $class_storage->hasSealedMethods($config)) {
            $result->non_existent_magic_method_ids[] = $method_id->__toString();

            return null;
        }

        $result->has_valid_method_call_type = true;
        $result->existent_method_ids[$method_id->__toString()] = true;

        // the call of __call() itself
        unset($result->magic_call_classes[(string) $method_id]);

        $array_values = array_map(
            static fn(PhpParser\Node\Arg $arg): PhpParser\Node\ArrayItem => new VirtualArrayItem(
                $arg->value,
                $arg->name ? new VirtualString($arg->name->name, $arg->name->getAttributes()) : null,
                false,
                $arg->getAttributes(),
                $arg->unpack,
            ),
            $stmt->getArgs(),
        );

        return new AtomicCallContext(
            new MethodIdentifier($fq_class_name, '__call'),
            [
                new VirtualArg(
                    new VirtualString($method_name_lc),
                    false,
                    false,
                    $stmt->getAttributes(),
                ),
                new VirtualArg(
                    new VirtualArray(
                        $array_values,
                        $stmt->getAttributes(),
                    ),
                    false,
                    false,
                    $stmt->getAttributes(),
                ),
            ],
        );
    }

    private static function handleFirstClassCallable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $pseudo_method_class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        ?Atomic $lhs_type_part,
        ?TNamedObject $mixin_type,
    ): void {
        $method_name_lc = $method_id->method_name;

        $found_method_and_class_storage = self::findPseudoMethodAndClassStorages(
            $codebase,
            $pseudo_method_class_storage,
            $method_name_lc,
        );

        if ($found_method_and_class_storage) {
            $result->has_valid_method_call_type = true;
            $result->existent_method_ids[$method_id->__toString()] = true;
            self::addFirstClassCallableReturnType(
                $result,
                $statements_analyzer,
                $codebase,
                $context,
                $stmt,
                $method_id,
                new TClosure(
                    $found_method_and_class_storage[0]->params,
                    $found_method_and_class_storage[0]->return_type,
                    $found_method_and_class_storage[0]->capabilities,
                ),
                $found_method_and_class_storage[0]->template_types ?? [],
                $found_method_and_class_storage[1],
                $pseudo_method_class_storage,
                $mixin_type ?? $lhs_type_part,
            );
        } elseif (!$class_storage->hasSealedMethods($config)) {
            // PHP creates the callable of a method the class forwards to `__call`
            $result->has_valid_method_call_type = true;
            $result->existent_method_ids[$method_id->__toString()] = true;

            $fq_class_name = $method_id->fq_class_name;
            $call_method_id = new MethodIdentifier($fq_class_name, '__call');
            $call_declaring_id = $codebase->methods->getDeclaringMethodId($call_method_id);

            if ($call_declaring_id !== null && $codebase->methods->hasStorage($call_declaring_id)) {
                $call_storage = $codebase->methods->getStorage($call_declaring_id);
                $call_self_class = $fq_class_name;

                self::addFirstClassCallableReturnType(
                    $result,
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $stmt,
                    $call_method_id,
                    new TClosure(
                        null,
                        $codebase->getMethodReturnType($call_method_id, $call_self_class),
                        $call_storage->capabilities,
                    ),
                    $call_storage->template_types ?? [],
                    $codebase->classlike_storage_provider->get($call_declaring_id->fq_class_name),
                    $class_storage,
                    $lhs_type_part,
                );
            } else {
                $result->return_type = Type::combineUnionTypes(Type::getClosure(), $result->return_type, $codebase);
            }
        } else {
            $result->non_existent_magic_method_ids[] = $method_id->__toString();
            $result->return_type = Type::combineUnionTypes(Type::getClosure(), $result->return_type, $codebase);
        }
    }

    /**
     * A pseudo-method is implemented by `__call`: a call to it needs what `__call` does, and what
     * its purity templates (`@method int run(Closure[_](): int $f)`) are bound to by the arguments.
     * Without a return type, the call is then analysed as a call to `__call`, which is charged for
     * `__call` itself.
     *
     * @param array<string, array<string, Union>> $found_generic_params
     */
    private static function analyzePseudoMethodPurity(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        ?string $lhs_var_id,
        MethodIdentifier $method_id,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        TemplateResult $template_result,
        array $found_generic_params,
        bool $runs_on_mixin,
    ): void {
        $cased_method_id = $class_storage->name . '::'
            . ($pseudo_method_storage->cased_name ?? $method_id->method_name);

        if (!$pseudo_method_storage->return_type) {
            $statements_analyzer->signalMutation(
                CallPurityResolver::getCallCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $pseudo_method_storage,
                    Capabilities::NONE,
                    $template_result,
                ),
                $context,
                'method ' . $cased_method_id,
                ImpureMethodCall::class,
                $stmt->name,
            );

            return;
        }

        self::analyzeMagicCallPurity(
            $statements_analyzer,
            $codebase,
            $stmt,
            $lhs_var_id,
            $cased_method_id,
            $method_id,
            $pseudo_method_storage->params,
            $class_storage,
            $context,
            $config,
            $result,
            $template_result,
            $found_generic_params,
            $pseudo_method_storage->purity_from_templates,
            $runs_on_mixin,
        );
    }

    /**
     * A call implemented by `__call` needs what `__call` does, with the parameters and purity templates of what is
     * called
     *
     * @param list<FunctionLikeParameter> $params
     * @param array<string, array<string, Union>> $found_generic_params
     * @param list<string> $purity_from_templates
     */
    private static function analyzeMagicCallPurity(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        ?string $lhs_var_id,
        string $cased_method_id,
        MethodIdentifier $method_id,
        array $params,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        TemplateResult $template_result,
        array $found_generic_params,
        array $purity_from_templates,
        bool $runs_on_mixin,
    ): void {
        $magic_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($class_storage->name, '__call'),
        );

        if ($magic_method_id === null) {
            return;
        }

        $call_storage = clone $codebase->methods->getStorage($magic_method_id);
        $call_storage->setParams($params);
        $call_storage->purity_from_templates = $purity_from_templates;

        MethodCallPurityAnalyzer::analyze(
            $statements_analyzer,
            $codebase,
            $stmt,
            $lhs_var_id,
            $cased_method_id,
            $method_id,
            $call_storage,
            $class_storage,
            $context,
            $config,
            $result,
            $template_result,
            $found_generic_params,
            $runs_on_mixin,
        );
    }

    /**
     * The arguments of a call of a `@method`, matched against the overload the call selects, with the template params
     * of the object it's called on
     *
     * @return array{MethodStorage, TemplateResult, array<string, array<string, Union>>}
     */
    private static function analyzePseudoMethodArgs(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        Context $context,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $pseudo_method_class_storage,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $defining_class_storage,
        ?Atomic $lhs_type_part,
        ?TNamedObject $mixin_type,
    ): array {
        $method_name_lc = $method_id->method_name;

        // `static` in the params is the object the method is called on, as for a declared method: the mixin
        // for a method of a mixin
        $static_type = $mixin_type ?? $lhs_type_part;
        $static_is_final = $mixin_type === null ? $class_storage->final : $pseudo_method_class_storage->final;
        // a return type that binds `static` to the object is expanded after the conditions are resolved
        $resolve_return_type = $mixin_type === null
            && !MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $lhs_type_part);

        $pseudo_method_storage = self::selectOverload(
            $statements_analyzer,
            $codebase,
            $stmt->getArgs(),
            $context,
            $defining_class_storage->pseudo_method_overloads[$method_name_lc] ?? null,
            $pseudo_method_storage,
            $static_type instanceof Atomic\TNamedObject
                ? static fn(MethodStorage $storage): MethodStorage => self::resolveStaticInParams(
                    $codebase,
                    $storage,
                    $defining_class_storage,
                    $static_type,
                    $static_is_final,
                    $resolve_return_type,
                )
                : null,
        );

        // the templates of a mixin's `@method` are those of the mixin, `$this` and static stay the class
        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $defining_class_storage,
            $pseudo_method_class_storage,
            $method_name_lc,
            $mixin_type ?? $lhs_type_part,
            $mixin_type === null
                && !$statements_analyzer->isStatic()
                && $method_id->fq_class_name === $context->self,
        );

        // the pseudo-method's own templates are the purity templates of its `_` params
        $template_result = new TemplateResult(
            $pseudo_method_storage->template_types ?? [],
            $found_generic_params ?? [],
        );

        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $pseudo_method_class_storage,
            $mixin_type ?? $lhs_type_part,
            $found_generic_params,
        );

        ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $stmt->getArgs(),
            $pseudo_method_storage->params,
            (string) $method_id,
            $context,
            $template_result->template_types !== [] || $template_result->lower_bounds !== []
                ? $template_result
                : null,
        );

        ArgumentsAnalyzer::checkArgumentsMatch(
            $statements_analyzer,
            $stmt->getArgs(),
            null,
            $pseudo_method_storage->params,
            $pseudo_method_storage,
            null,
            $template_result,
            new CodeLocation($statements_analyzer, $stmt),
            $context,
        );

        return [$pseudo_method_storage, $template_result, $found_generic_params ?? []];
    }

    /**
     * The arguments of a call through `__call` or `__callStatic` that a return type provider types. A params provider,
     * or else the `@method` the call goes through, gives their parameters. A method the class declares and the caller
     * can't access isn't the one called: only a params provider gives its parameters.
     *
     * @param (Closure(): ?MethodStorage)|null $analyze_pseudo_method_args checks the arguments against the `@method`
     *     the call goes through, as a call the provider doesn't type does, and returns the overload it selects
     * @return ?MethodStorage the `@method` overload the arguments were checked against
     */
    public static function checkMagicCallArgs(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        Context $context,
        ?Closure $analyze_pseudo_method_args = null,
    ): ?MethodStorage {
        $code_location = new CodeLocation($statements_analyzer->getSource(), $stmt);

        if ($analyze_pseudo_method_args === null
            && $codebase->methods->getDeclaringMethodId($method_id) === null
            && $codebase->methods->getDeclaringMethodId($method_id, true) !== null
        ) {
            CallAnalyzer::checkMethodArgs(
                $method_id,
                $stmt->getArgs(),
                new TemplateResult([], []),
                $context,
                $code_location,
                $statements_analyzer,
            );

            return null;
        }

        $params = $codebase->methods->params_provider->has($method_id->fq_class_name)
            ? $codebase->methods->params_provider->getMethodParams(
                $method_id->fq_class_name,
                $method_id->method_name,
                $stmt->getArgs(),
                $statements_analyzer,
                $context,
                $code_location,
            )
            : null;

        if ($params === null && $analyze_pseudo_method_args !== null) {
            return $analyze_pseudo_method_args();
        }

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $stmt->getArgs(),
            $params,
            $params !== null ? (string) $method_id : null,
            $context,
        ) === false
            || $params === null
        ) {
            return null;
        }

        ArgumentsAnalyzer::checkArgumentsMatch(
            $statements_analyzer,
            $stmt->getArgs(),
            $method_id,
            $params,
            null,
            null,
            new TemplateResult([], []),
            $code_location,
            $context,
        );

        return null;
    }

    /**
     * @param array<string, bool> $all_intersection_existent_method_ids
     * @param ?MethodIdentifier $forwarded_method_id the method of a mixin the call of the `@method` of the class is
     *     forwarded to
     */
    public static function handleMissingOrMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        bool $is_interface,
        Context $context,
        Config $config,
        ?Union $all_intersection_return_type,
        array $all_intersection_existent_method_ids,
        ?string $intersection_method_id,
        string $cased_method_id,
        AtomicMethodCallAnalysisResult $result,
        ?Atomic $lhs_type_part,
        ?MethodIdentifier $forwarded_method_id = null,
    ): void {
        $fq_class_name = $method_id->fq_class_name;
        $method_name_lc = $method_id->method_name;

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $found_method_and_class_storage = self::findPseudoMethodAndClassStorages(
            $codebase,
            $class_storage,
            $method_name_lc,
        );

        if (($is_interface || $config->use_phpdoc_method_without_magic_or_parent)
            && $found_method_and_class_storage
        ) {
            $result->has_valid_method_call_type = true;
            $result->existent_method_ids[$method_id->__toString()] = true;

            [$pseudo_method_storage, $defining_class_storage] = $found_method_and_class_storage;

            // `static` in the params is the object the method is called on
            $pseudo_method_storage = self::selectOverload(
                $statements_analyzer,
                $codebase,
                $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
                $context,
                $stmt->isFirstClassCallable()
                    ? null
                    : $defining_class_storage->pseudo_method_overloads[$method_name_lc] ?? null,
                $pseudo_method_storage,
                $lhs_type_part instanceof Atomic\TNamedObject
                    ? static fn(MethodStorage $storage): MethodStorage => self::resolveStaticInParams(
                        $codebase,
                        $storage,
                        $defining_class_storage,
                        $lhs_type_part,
                        $class_storage->final,
                        false,
                    )
                    : null,
            );

            if ($stmt->isFirstClassCallable()) {
                self::addFirstClassCallableReturnType(
                    $result,
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $stmt,
                    $method_id,
                    new TClosure(
                        $pseudo_method_storage->params,
                        $pseudo_method_storage->return_type,
                        $pseudo_method_storage->capabilities,
                    ),
                    $pseudo_method_storage->template_types ?? [],
                    $defining_class_storage,
                    $class_storage,
                    $lhs_type_part,
                );
                return;
            }

            $result->magic_call_classes[(string) $method_id] = $fq_class_name;

            if (!$context->isSuppressingExceptions($statements_analyzer)) {
                $context->mergeFunctionExceptions(
                    $pseudo_method_storage,
                    new CodeLocation($statements_analyzer, $stmt->name),
                    $statements_analyzer->getCodebase(),
                );
            }

            $found_generic_params = ClassTemplateParamCollector::collect(
                $codebase,
                $defining_class_storage,
                $class_storage,
                $method_name_lc,
                $lhs_type_part,
                !$statements_analyzer->isStatic() && $method_id->fq_class_name === $context->self,
            );

            $template_result = new TemplateResult(
                $pseudo_method_storage->template_types ?? [],
                $found_generic_params ?? [],
            );

            ClassTemplateParamCollector::markStarBindings(
                $template_result,
                $codebase,
                $class_storage,
                $lhs_type_part,
                $found_generic_params,
            );

            if (ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                $pseudo_method_storage->params,
                (string) $method_id,
                $context,
                $template_result,
            ) === false) {
                return;
            }

            ArgumentsAnalyzer::checkArgumentsMatch(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                $pseudo_method_storage->params,
                $pseudo_method_storage,
                null,
                $template_result,
                new CodeLocation($statements_analyzer, $stmt->name),
                $context,
            );

            if ($forwarded_method_id !== null) {
                $result->forwarded_call_nodes += MagicCallTaints::taintForwardedCall(
                    $statements_analyzer,
                    $stmt,
                    $forwarded_method_id,
                    $pseudo_method_storage,
                );
            }

            if ($pseudo_method_storage->return_type) {
                $return_type_candidate = MethodCallReturnTypeFetcher::replaceTemplateTypes(
                    $pseudo_method_storage->return_type,
                    $template_result,
                    $method_id,
                    count($stmt->getArgs()),
                    $codebase,
                );

                if ($all_intersection_return_type) {
                    $return_type_candidate = Type::intersectUnionTypes(
                        $all_intersection_return_type,
                        $return_type_candidate,
                        $codebase,
                    ) ?? Type::getMixed();
                }

                $return_type_candidate = TypeExpander::expandUnion(
                    $codebase,
                    $return_type_candidate,
                    $defining_class_storage->name,
                    $lhs_type_part instanceof Atomic\TNamedObject ? $lhs_type_part : $fq_class_name,
                    $defining_class_storage->parent_class,
                    true,
                    false,
                    $class_storage->final
                        || MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $lhs_type_part),
                );

                $result->return_type = Type::combineUnionTypes($return_type_candidate, $result->return_type);

                return;
            }

            $result->return_type = Type::getMixed();

            return;
        }

        if ($stmt->isFirstClassCallable()) {
            $result->non_existent_class_method_ids[] = $method_id->__toString();
            $result->return_type = Type::getClosure();
            return;
        }

        if (!AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result)) {
            return;
        }

        // a part may know the method exists without knowing what it returns, like __invoke() of a callable-object
        if ($all_intersection_existent_method_ids) {
            $result->existent_method_ids = array_merge(
                $result->existent_method_ids,
                $all_intersection_existent_method_ids,
            );

            $result->return_type = Type::combineUnionTypes(
                $all_intersection_return_type ?? Type::getMixed(),
                $result->return_type,
            );

            return;
        }

        if ((!$is_interface && !$config->use_phpdoc_method_without_magic_or_parent)
            || !isset($class_storage->pseudo_methods[$method_name_lc])
        ) {
            if ($is_interface) {
                $result->non_existent_interface_method_ids[] = $intersection_method_id ?: $cased_method_id;
            } else {
                $result->non_existent_class_method_ids[] = $intersection_method_id ?: $cased_method_id;
            }
        }
    }

    /**
     * Adds the closure of a first-class callable of a pseudo-method, typed as the call (see
     * MethodCallReturnTypeFetcher::getFirstClassCallableType()), to those of the other types of the receiver
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     */
    private static function addFirstClassCallableReturnType(
        AtomicMethodCallAnalysisResult $result,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        TClosure $closure,
        array $method_template_types,
        ClassLikeStorage $defining_class_storage,
        ClassLikeStorage $class_storage,
        ?Atomic $lhs_type_part,
    ): void {
        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $defining_class_storage,
            $class_storage,
            $method_id->method_name,
            $lhs_type_part,
            !$statements_analyzer->isStatic() && $method_id->fq_class_name === $context->self,
        );

        $template_result = new TemplateResult([], $found_generic_params ?? []);
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $class_storage,
            $lhs_type_part,
            $found_generic_params,
        );

        $return_type = MethodCallReturnTypeFetcher::getFirstClassCallableType(
            $codebase,
            $stmt,
            $closure,
            $template_result,
            $method_template_types,
            $defining_class_storage->name,
            $lhs_type_part instanceof Atomic\TNamedObject ? $lhs_type_part : $method_id->fq_class_name,
            $defining_class_storage->parent_class,
            $class_storage->final || MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $lhs_type_part),
        );

        $result->return_type = Type::combineUnionTypes($return_type, $result->return_type, $codebase);
    }

    /**
     * The overload of a `@method` declared more than once that the call selects (see OverloadSelector::select()),
     * the declared one when it has no overloads
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param non-empty-list<MethodStorage>|null $overloads
     * @param (Closure[_](MethodStorage): MethodStorage)|null $resolve applied to every overload before the arguments
     *     are matched against it, so that the choice sees the object the method is called on
     */
    public static function selectOverload(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        array $args,
        Context $context,
        ?array $overloads,
        MethodStorage $default,
        ?Closure $resolve = null,
    ): MethodStorage {
        if ($resolve !== null) {
            $default = $resolve($default);
            $overloads = $overloads !== null ? array_map($resolve, $overloads) : null;
        }

        if ($overloads === null) {
            return $default;
        }

        return OverloadSelector::select($statements_analyzer, $codebase, $args, $context, $overloads);
    }

    /**
     * Try to find matching pseudo method over ancestors (including interfaces).
     *
     * Returns the pseudo method if exists, with its defining class storage.
     * If the method is not declared, null is returned.
     *
     * @param ClassLikeStorage $static_class_storage The called class
     * @param lowercase-string $method_name_lc
     * @return array{MethodStorage, ClassLikeStorage}|null
     * @psalm-mutation-free
     */
    public static function findPseudoMethodAndClassStorages(
        Codebase $codebase,
        ClassLikeStorage $static_class_storage,
        string $method_name_lc,
    ): ?array {
        if (isset($static_class_storage->declaring_pseudo_method_ids[$method_name_lc])) {
            $method_id = $static_class_storage->declaring_pseudo_method_ids[$method_name_lc];
            $class_storage = $codebase->classlikes->getStorageFor($method_id->fq_class_name);

            if ($class_storage && isset($class_storage->pseudo_methods[$method_name_lc])) {
                return [$class_storage->pseudo_methods[$method_name_lc], $class_storage];
            }
        }

        if ($pseudo_method_storage = $static_class_storage->pseudo_methods[$method_name_lc] ?? null) {
            return [$pseudo_method_storage, $static_class_storage];
        }

        foreach ($static_class_storage->class_implements as $fq_class_name => $_) {
            $class_storage = $codebase->classlikes->getStorageFor($fq_class_name);

            if ($class_storage && isset($class_storage->pseudo_methods[$method_name_lc])) {
                return [
                    $class_storage->pseudo_methods[$method_name_lc],
                    $class_storage,
                ];
            }
        }

        return null;
    }
}

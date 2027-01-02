<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\MethodComparator;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ConditionExpander;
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
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_is_list;
use function array_map;
use function array_merge;
use function count;
use function strtolower;

/**
 * @internal
 */
final class MissingMethodCallHandler
{
    /**
     * The pseudo method with `static` in its params, and in the bounds of the templates of its conditional return
     * type, resolved to the object it is called on; also in its return type unless that stays the caller's (a mixin).
     * A null receiver binds only `self` and `parent` in the params and template bounds.
     */
    public static function resolveStaticInParams(
        Codebase $codebase,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $self_class_storage,
        ?TNamedObject $static_type,
        bool $final,
        bool $resolve_return_type = true,
    ): MethodStorage {
        $expand = $static_type === null
            ? static function (Union $type) use ($self_class_storage): Union {
                $type = $type->replaceClassLike('self', $self_class_storage->name);

                return $self_class_storage->parent_class === null
                    ? $type
                    : $type->replaceClassLike('parent', $self_class_storage->parent_class);
            }
            : static fn(Union $type): Union => TypeExpander::expandUnion(
                $codebase,
                $type,
                $self_class_storage->name,
                $static_type,
                $self_class_storage->parent_class,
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

        if ($static_type !== null && $resolved_storage->return_type !== null) {
            if ($resolve_return_type) {
                $resolved_storage->return_type = $expand($resolved_storage->return_type);
            } else {
                (new ConditionExpander(
                    $codebase,
                    $self_class_storage->name,
                    $static_type,
                    $self_class_storage->parent_class,
                    $final,
                ))->traverse($resolved_storage->return_type);
            }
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
     * A call going through `__call()`
     *
     * @param array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null $mixin
     *     the mixin, bound for the receiver, whose `@method` the call goes to
     * @param TNamedObject|TTemplateParam $static_type what `static` is in what the method returns
     * @param bool $return_type_provider_asked whether the return type provider of the class was asked already, for
     *     $provided_return_type
     */
    public static function handleMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        Context $context,
        ?Union $all_intersection_return_type,
        AtomicMethodCallAnalysisResult $result,
        TNamedObject $lhs_type_part,
        Atomic $static_type,
        ?string $lhs_var_id,
        ?array $mixin,
        ?Union $provided_return_type,
        bool $return_type_provider_asked,
        bool $runs_on_mixin,
    ): ?AtomicCallContext {
        $pseudo_method_class_storage = $mixin['storage'] ?? $class_storage;
        $mixin_type = $mixin['type'] ?? null;

        $found_method_and_class_storage = self::findPseudoMethodAndClassStorages(
            $codebase,
            $pseudo_method_class_storage,
            $method_id->method_name,
        );

        if ($stmt->isFirstClassCallable()) {
            self::handleFirstClassCallable(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $class_storage,
                $pseudo_method_class_storage,
                $found_method_and_class_storage,
                $context,
                $result,
                $lhs_type_part,
                $static_type,
                $mixin_type,
            );

            return null;
        }

        $result->magic_call_classes[(string) $method_id] = $method_id->fq_class_name;

        // Merged before the return type provider short-circuit, which would skip it otherwise
        if ($found_method_and_class_storage && !$context->isSuppressingExceptions($statements_analyzer)) {
            $context->mergeFunctionExceptions(
                $found_method_and_class_storage[0],
                new CodeLocation($statements_analyzer, $stmt_name),
                $codebase,
            );
        }

        if (!$return_type_provider_asked) {
            $provided_return_type = MethodCallReturnTypeFetcher::getReturnTypeOfProvider(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null,
            );
        }

        if (!$provided_return_type && $mixin === null && $found_method_and_class_storage) {
            $provided_return_type = self::getReturnTypeOfDeclaringClassProvider(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt_name,
                $method_id,
                $found_method_and_class_storage[1]->name,
                $context,
                $lhs_type_part,
            );
        }

        $analyze_pseudo_method_args = $found_method_and_class_storage
            ? static fn(): array => self::analyzePseudoMethodArgs(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt_name,
                $method_id,
                $context,
                $pseudo_method_class_storage,
                $found_method_and_class_storage[0],
                $found_method_and_class_storage[1],
                $lhs_type_part,
                $mixin_type,
            )
            : null;

        if ($provided_return_type) {
            self::addReturnType($codebase, $result, $provided_return_type, $all_intersection_return_type);
            self::markMethodFound($result, $method_id);

            self::checkMagicCallArgs(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $context,
                $analyze_pseudo_method_args,
            );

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
                $result,
                new TemplateResult([], $call_template_params),
                $call_template_params,
                [],
                $runs_on_mixin,
            );

            return null;
        }

        if ($found_method_and_class_storage && $analyze_pseudo_method_args) {
            self::markMethodFound($result, $method_id);

            [$pseudo_method_storage, $template_result, $found_generic_params] = $analyze_pseudo_method_args();

            // whatever `__call()` is said to return; the `$this` of the `@method` of a mixin is the mixin
            $returns_this = $mixin === null
                && !$runs_on_mixin
                && $pseudo_method_storage->returns_this
                && ReturnsThisAnalyzer::mayReturnThis($stmt);

            self::analyzePseudoMethodPurity(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt_name,
                $lhs_var_id,
                $method_id,
                $pseudo_method_storage,
                $class_storage,
                $context,
                $result,
                $template_result,
                $found_generic_params,
                $lhs_type_part,
                $runs_on_mixin,
            );

            if ($returns_this) {
                ReturnsThisAnalyzer::markReturningThis($stmt);
            }

            if ($pseudo_method_storage->return_type) {
                self::addReturnType(
                    $codebase,
                    $result,
                    self::getPseudoMethodReturnType(
                        $codebase,
                        $stmt,
                        $method_id,
                        $pseudo_method_storage->return_type,
                        $template_result,
                        MethodComparator::getSelfStorage(
                            $codebase,
                            $found_method_and_class_storage[1],
                            $pseudo_method_class_storage,
                        ),
                        $class_storage,
                        $static_type,
                    ),
                    $all_intersection_return_type,
                );

                return null;
            }
        } elseif ($all_intersection_return_type === null && $class_storage->hasSealedMethods($codebase->config)) {
            $result->non_existent_magic_method_ids[] = $method_id->__toString();
            $magic_call_return_type = self::getMagicCallReturnType(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt_name,
                $method_id,
                $class_storage,
                $lhs_type_part,
                $static_type,
            );

            if ($magic_call_return_type !== null) {
                $result->undefined_magic_method_return_type = Type::combineUnionTypes(
                    $result->undefined_magic_method_return_type,
                    $magic_call_return_type,
                    $codebase,
                );
            }

            return null;
        }

        self::markMethodFound($result, $method_id);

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
            new MethodIdentifier($method_id->fq_class_name, '__call'),
            [
                // PHP passes the name as the call writes it
                new VirtualArg(
                    new VirtualString($stmt_name->name),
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

    private static function markMethodFound(AtomicMethodCallAnalysisResult $result, MethodIdentifier $method_id): void
    {
        $result->has_valid_method_call_type = true;
        $result->existent_method_ids[(string) $method_id] = true;
    }

    /**
     * Adds what a method returns, narrowed by what the other members of an intersection receiver return, to what it
     * returns for the other types of the receiver
     */
    private static function addReturnType(
        Codebase $codebase,
        AtomicMethodCallAnalysisResult $result,
        Union $return_type,
        ?Union $all_intersection_return_type,
    ): void {
        if ($all_intersection_return_type) {
            $return_type = Type::intersectUnionTypes(
                $all_intersection_return_type,
                $return_type,
                $codebase,
            ) ?? Type::getMixed();
        }

        $result->return_type = Type::combineUnionTypes($return_type, $result->return_type, $codebase);
    }

    /**
     * As for a method the class inherits, the provider of the class declaring the `@method` comes after its own
     */
    private static function getReturnTypeOfDeclaringClassProvider(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        MethodIdentifier $method_id,
        string $declaring_class_name,
        Context $context,
        TNamedObject $lhs_type_part,
    ): ?Union {
        $return_type_provider = $codebase->methods->return_type_provider;

        if (strtolower($declaring_class_name) === strtolower($method_id->fq_class_name)
            || !$return_type_provider->has($declaring_class_name)
        ) {
            return null;
        }

        return $return_type_provider->getReturnType(
            $statements_analyzer,
            $declaring_class_name,
            $method_id->method_name,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $stmt_name),
            $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null,
            $method_id->fq_class_name,
            $method_id->method_name,
        );
    }

    /**
     * @param array{MethodStorage, ClassLikeStorage}|null $found_method_and_class_storage
     * @param TNamedObject|TTemplateParam $static_type
     */
    private static function handleFirstClassCallable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $pseudo_method_class_storage,
        ?array $found_method_and_class_storage,
        Context $context,
        AtomicMethodCallAnalysisResult $result,
        TNamedObject $lhs_type_part,
        Atomic $static_type,
        ?TNamedObject $mixin_type,
    ): void {
        if (!$found_method_and_class_storage && $class_storage->hasSealedMethods($codebase->config)) {
            $result->non_existent_magic_method_ids[] = $method_id->__toString();
            $result->return_type = Type::combineUnionTypes(Type::getClosure(), $result->return_type, $codebase);

            return;
        }

        // PHP creates the callable of a method the class forwards to `__call`
        self::markMethodFound($result, $method_id);

        $call_method_id = new MethodIdentifier($method_id->fq_class_name, '__call');
        $call_declaring_id = $codebase->methods->getDeclaringMethodId($call_method_id);
        $call_storage = $call_declaring_id !== null && $codebase->methods->hasStorage($call_declaring_id)
            ? $codebase->methods->getStorage($call_declaring_id)
            : null;
        $call_self_class = $method_id->fq_class_name;

        $closure_type = $call_storage !== null && $call_declaring_id !== null
            ? self::getFirstClassCallableType(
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
                $static_type,
                true,
            )
            : Type::getClosure();

        if ($found_method_and_class_storage) {
            [$pseudo_method_storage, $defining_class_storage] = $found_method_and_class_storage;

            // `static` in the params is the mixin, as in a call
            if ($mixin_type !== null) {
                $pseudo_method_storage = self::resolveStaticInParams(
                    $codebase,
                    $pseudo_method_storage,
                    MethodComparator::getSelfStorage(
                        $codebase,
                        $defining_class_storage,
                        $pseudo_method_class_storage,
                    ),
                    $mixin_type,
                    $pseudo_method_class_storage->final,
                    false,
                );
            }

            $pseudo_method_closure_type = self::getFirstClassCallableType(
                $statements_analyzer,
                $codebase,
                $context,
                $stmt,
                $method_id,
                new TClosure(
                    $pseudo_method_storage->params,
                    $pseudo_method_storage->return_type,
                    // calling the closure runs `__call`, and what the purity templates of the `@method` stand for
                    $call_storage === null || $pseudo_method_storage->purity_from_templates !== []
                        ? $pseudo_method_storage->capabilities
                        : $call_storage->capabilities,
                ),
                $pseudo_method_storage->template_types ?? [],
                $defining_class_storage,
                $pseudo_method_class_storage,
                $mixin_type ?? $lhs_type_part,
                $static_type,
                $mixin_type === null,
            );

            $pseudo_method_closure = $pseudo_method_closure_type->getSingleAtomic();
            $call_closure = $closure_type->getSingleAtomic();

            // a `@method` without a return type returns what `__call` does, whose templates are its own
            $closure_type = !$pseudo_method_storage->return_type
                && $pseudo_method_closure instanceof TClosure
                && $call_closure instanceof TClosure
                    ? new Union([$pseudo_method_closure->replace(
                        $pseudo_method_closure->params,
                        $call_closure->return_type,
                    )])
                    : $pseudo_method_closure_type;
        }

        $result->return_type = Type::combineUnionTypes($closure_type, $result->return_type, $codebase);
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
        PhpParser\Node\Identifier $stmt_name,
        ?string $lhs_var_id,
        MethodIdentifier $method_id,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $class_storage,
        Context $context,
        AtomicMethodCallAnalysisResult $result,
        TemplateResult $template_result,
        array $found_generic_params,
        TNamedObject $lhs_type_part,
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
                $stmt_name,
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
            $result,
            $template_result,
            ClassTemplateParamCollector::addMagicCallParams(
                $codebase,
                $found_generic_params,
                $class_storage,
                $lhs_type_part,
                $lhs_var_id === '$this',
            ),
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
            $codebase->config,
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
        PhpParser\Node\Identifier $stmt_name,
        MethodIdentifier $method_id,
        Context $context,
        ClassLikeStorage $pseudo_method_class_storage,
        MethodStorage $pseudo_method_storage,
        ClassLikeStorage $defining_class_storage,
        TNamedObject $lhs_type_part,
        ?TNamedObject $mixin_type,
    ): array {
        $method_name_lc = $method_id->method_name;

        // `static` in the params is the object the method is called on, as for a declared method: the mixin
        // for a method of a mixin
        $static_type = $mixin_type ?? $lhs_type_part;

        $self_class_storage = MethodComparator::getSelfStorage(
            $codebase,
            $defining_class_storage,
            $pseudo_method_class_storage,
        );

        $pseudo_method_storage = self::selectOverload(
            $statements_analyzer,
            $codebase,
            $stmt->getArgs(),
            $context,
            $defining_class_storage->pseudo_method_overloads[$method_name_lc] ?? null,
            $pseudo_method_storage,
            static fn(MethodStorage $storage): MethodStorage => self::resolveStaticInParams(
                $codebase,
                $storage,
                $self_class_storage,
                $static_type,
                $pseudo_method_class_storage->final,
                // expanded once its templates are replaced
                false,
            ),
        );

        // the templates of a mixin's `@method` are those of the mixin, `$this` and static stay the class
        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $defining_class_storage,
            $pseudo_method_class_storage,
            $method_name_lc,
            $static_type,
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
            $static_type,
            $found_generic_params,
        );

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $stmt->getArgs(),
            $pseudo_method_storage->params,
            (string) $method_id,
            $context,
            $template_result->template_types !== [] || $template_result->lower_bounds !== []
                ? $template_result
                : null,
        ) !== false) {
            ArgumentsAnalyzer::checkArgumentsMatch(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                $pseudo_method_storage->params,
                $pseudo_method_storage,
                null,
                $template_result,
                new CodeLocation($statements_analyzer, $stmt_name),
                $context,
            );
        }

        return [$pseudo_method_storage, $template_result, $found_generic_params ?? []];
    }

    /**
     * What `__call()` says it returns, given the name and the array of arguments PHP passes it
     *
     * @param TNamedObject|TTemplateParam $static_type
     */
    private static function getMagicCallReturnType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        TNamedObject $lhs_type_part,
        Atomic $static_type,
    ): ?Union {
        $call_method_id = new MethodIdentifier($method_id->fq_class_name, '__call');
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($call_method_id);

        if ($declaring_method_id === null) {
            return null;
        }

        $self_class = null;
        $return_type = $codebase->methods->getMethodReturnType($codebase, $call_method_id, $self_class);

        if ($return_type === null || $return_type->isMixed()) {
            return null;
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);
        $call_storage = $codebase->methods->getStorage($declaring_method_id);

        $template_result = new TemplateResult($call_storage->template_types ?? [], ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $class_storage,
            '__call',
            $lhs_type_part,
        ) ?? []);

        $passed_types = [
            Type::getString($stmt_name->name),
            self::getMagicCallArgsType($statements_analyzer, $stmt),
        ];

        foreach ($passed_types as $offset => $passed_type) {
            $param_type = $call_storage->params[$offset]->type ?? null;

            if ($param_type !== null && ($call_storage->template_types ?? []) !== []) {
                TemplateStandinTypeReplacer::fillTemplateResult(
                    $param_type,
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $passed_type,
                    $offset,
                );
            }
        }

        return self::getPseudoMethodReturnType(
            $codebase,
            $stmt,
            $call_method_id,
            $return_type,
            $template_result,
            $declaring_class_storage,
            $class_storage,
            $static_type,
            count($passed_types),
        );
    }

    /**
     * The array of the arguments of a call that `__call()` gets
     *
     * @psalm-capabilities read-props
     */
    private static function getMagicCallArgsType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
    ): Union {
        $properties = [];

        foreach ($stmt->getArgs() as $offset => $arg) {
            if ($arg->unpack) {
                return Type::getArray();
            }

            $properties[$arg->name->name ?? $offset] = $statements_analyzer->node_data->getType($arg->value)
                ?? Type::getMixed();
        }

        return $properties === []
            ? Type::getEmptyArray()
            : new Union([TKeyedArray::make($properties, is_list: array_is_list($properties))]);
    }

    /**
     * @param TNamedObject|TTemplateParam $static_type
     */
    private static function getPseudoMethodReturnType(
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        Union $return_type,
        TemplateResult $template_result,
        ClassLikeStorage $self_class_storage,
        ClassLikeStorage $class_storage,
        Atomic $static_type,
        ?int $arg_count = null,
    ): Union {
        return TypeExpander::expandUnion(
            $codebase,
            MethodCallReturnTypeFetcher::replaceTemplateTypes(
                $return_type,
                $template_result,
                $method_id,
                $arg_count ?? count($stmt->getArgs()),
                $codebase,
            ),
            $self_class_storage->name,
            $static_type,
            $self_class_storage->parent_class,
            true,
            false,
            $class_storage->final || MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $static_type),
        );
    }

    /**
     * The arguments of a call through `__call` or `__callStatic` that a return type provider types. A params provider,
     * or else the `@method` the call goes through, gives their parameters. A method the class declares and the caller
     * can't access isn't the one called: only a params provider gives its parameters.
     *
     * @param (Closure(): mixed)|null $analyze_pseudo_method_args checks the arguments against the `@method` the call
     *     goes through, as a call the provider doesn't type does
     */
    public static function checkMagicCallArgs(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        Context $context,
        ?Closure $analyze_pseudo_method_args = null,
    ): void {
        $code_location = new CodeLocation($statements_analyzer, $stmt);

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

            return;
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
            $analyze_pseudo_method_args();

            return;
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
            return;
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
    }

    /**
     * A call of a method the class doesn't have, without a `__call()` to go through
     *
     * @param array<string, bool> $all_intersection_existent_method_ids
     * @param string $non_existent_method_id how an issue names the method
     * @param TNamedObject|TTemplateParam $static_type what `static` is in what the method returns
     */
    public static function handleMissingOrMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        MethodIdentifier $method_id,
        bool $is_interface,
        Context $context,
        ?Union $all_intersection_return_type,
        array $all_intersection_existent_method_ids,
        string $non_existent_method_id,
        AtomicMethodCallAnalysisResult $result,
        TNamedObject $lhs_type_part,
        Atomic $static_type,
    ): void {
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        $found_method_and_class_storage
            = $is_interface || $codebase->config->use_phpdoc_method_without_magic_or_parent
                ? self::findPseudoMethodAndClassStorages($codebase, $class_storage, $method_id->method_name)
                : null;

        if ($found_method_and_class_storage) {
            self::markMethodFound($result, $method_id);

            [$pseudo_method_storage, $defining_class_storage] = $found_method_and_class_storage;

            if ($stmt->isFirstClassCallable()) {
                self::addReturnType(
                    $codebase,
                    $result,
                    self::getFirstClassCallableType(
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
                        $static_type,
                        true,
                    ),
                    // the closure of a member without the method says nothing
                    $all_intersection_existent_method_ids !== [] ? $all_intersection_return_type : null,
                );

                return;
            }

            $result->magic_call_classes[(string) $method_id] = $method_id->fq_class_name;

            if (!$context->isSuppressingExceptions($statements_analyzer)) {
                $context->mergeFunctionExceptions(
                    $pseudo_method_storage,
                    new CodeLocation($statements_analyzer, $stmt_name),
                    $codebase,
                );
            }

            [$pseudo_method_storage, $template_result] = self::analyzePseudoMethodArgs(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt_name,
                $method_id,
                $context,
                $class_storage,
                $pseudo_method_storage,
                $defining_class_storage,
                $lhs_type_part,
                null,
            );

            if ($pseudo_method_storage->return_type) {
                self::addReturnType(
                    $codebase,
                    $result,
                    self::getPseudoMethodReturnType(
                        $codebase,
                        $stmt,
                        $method_id,
                        $pseudo_method_storage->return_type,
                        $template_result,
                        MethodComparator::getSelfStorage($codebase, $defining_class_storage, $class_storage),
                        $class_storage,
                        $static_type,
                    ),
                    $all_intersection_return_type,
                );
            } else {
                self::addReturnType(
                    $codebase,
                    $result,
                    $all_intersection_return_type ?? Type::getMixed(),
                    null,
                );
            }

            return;
        }

        if ($stmt->isFirstClassCallable() && !$all_intersection_existent_method_ids) {
            $result->non_existent_class_method_ids[] = $method_id->__toString();
            $result->return_type = Type::getClosure();
            return;
        }

        if (!AtomicMethodCallAnalyzer::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result)) {
            return;
        }

        // a part may know the method exists without knowing what it returns, like __invoke() of a callable-object
        if ($all_intersection_existent_method_ids !== []) {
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

        if ($is_interface) {
            $result->non_existent_interface_method_ids[] = $non_existent_method_id;
        } else {
            $result->non_existent_class_method_ids[] = $non_existent_method_id;
        }
    }

    /**
     * The closure of a first-class callable of a pseudo-method, typed as the call (see
     * MethodCallReturnTypeFetcher::getFirstClassCallableType())
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     * @param TNamedObject $receiver_type the type giving the class templates: the mixin for a method of a mixin
     * @param TNamedObject|TTemplateParam $static_type
     */
    private static function getFirstClassCallableType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        TClosure $closure,
        array $method_template_types,
        ClassLikeStorage $defining_class_storage,
        ClassLikeStorage $class_storage,
        TNamedObject $receiver_type,
        Atomic $static_type,
        bool $may_be_self_call,
    ): Union {
        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $defining_class_storage,
            $class_storage,
            $method_id->method_name,
            $receiver_type,
            $may_be_self_call && !$statements_analyzer->isStatic() && $method_id->fq_class_name === $context->self,
        );

        $template_result = new TemplateResult([], $found_generic_params ?? []);
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $class_storage,
            $receiver_type,
            $found_generic_params,
        );

        $self_class_storage = MethodComparator::getSelfStorage($codebase, $defining_class_storage, $class_storage);

        return MethodCallReturnTypeFetcher::getFirstClassCallableType(
            $codebase,
            $stmt,
            $closure,
            $template_result,
            $method_template_types,
            $self_class_storage->name,
            $static_type,
            $self_class_storage->parent_class,
            $class_storage->final || MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $static_type),
        );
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
        if ($overloads === null) {
            return $resolve !== null ? $resolve($default) : $default;
        }

        return OverloadSelector::select(
            $statements_analyzer,
            $codebase,
            $args,
            $context,
            $resolve !== null ? array_map($resolve, $overloads) : $overloads,
        );
    }

    /**
     * Try to find matching pseudo method over ancestors (including interfaces).
     *
     * Returns the pseudo method if exists, with the storage of the class whose docblock declares it, which has its
     * overloads and its templates. If the method is not declared, null is returned.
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
        $found_method_and_class_storage = self::findOwnOrInheritedPseudoMethod(
            $codebase,
            $static_class_storage,
            $method_name_lc,
        );

        if ($found_method_and_class_storage !== null) {
            return $found_method_and_class_storage;
        }

        foreach ($static_class_storage->class_implements as $fq_class_name => $_) {
            $interface_storage = $codebase->classlikes->getStorageFor($fq_class_name);
            $found_method_and_class_storage = $interface_storage
                ? self::findOwnOrInheritedPseudoMethod($codebase, $interface_storage, $method_name_lc)
                : null;

            if ($found_method_and_class_storage !== null) {
                return $found_method_and_class_storage;
            }
        }

        return null;
    }

    /**
     * @param lowercase-string $method_name_lc
     * @return array{MethodStorage, ClassLikeStorage}|null
     * @psalm-mutation-free
     */
    private static function findOwnOrInheritedPseudoMethod(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name_lc,
    ): ?array {
        $declaring_method_id = $class_storage->declaring_pseudo_method_ids[$method_name_lc] ?? null;
        $declaring_class_storage = $declaring_method_id !== null
            ? $codebase->classlikes->getStorageFor($declaring_method_id->fq_class_name)
            : null;

        // a plugin can add a `@method` without its declaring id
        foreach ([$declaring_class_storage, $class_storage] as $storage) {
            if (isset($storage->pseudo_methods[$method_name_lc])) {
                return [$storage->pseudo_methods[$method_name_lc], $storage];
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function min;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final class ReturnTypeVariables
{
    /**
     * A template of the called function-like that its arguments only bind from below may be any wider type: as an
     * invariant type argument of the object it returns (`Collection<R>`), it stays open to widening, as the templates
     * of a `new` do: as a type variable, or as an inferred argument (TypeArgumentProjection::Inferred) if nothing can
     * constrain it later. A template the call also gives out in another type (`Pair<R, list<R>>`, `@param-out R`,
     * `@psalm-self-out self<R>`), which widening would not reach, is pinned. One the call gives nothing for
     * (`collect()`, `collect([])`) stays open in the same way, until the first value the object takes.
     *
     * @param FunctionLikeStorage|MethodIdentifier $callee what declares the parameters
     * @param ?string $static_class the class `static` stands for in the signature of a method
     */
    public static function open(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        Union $return_type,
        TemplateResult $template_result,
        ?string $static_class = null,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $atomic_types = [];
        $opened = false;

        foreach ($return_type->getAtomicTypes() as $atomic_type) {
            $class_name = $atomic_type instanceof TGenericObject
                ? self::getClassName($codebase, $atomic_type, $callee)
                : null;

            if ($atomic_type instanceof TGenericObject
                && $class_name !== null
                && $codebase->classlike_storage_provider->has($class_name)
            ) {
                $storage = $codebase->classlike_storage_provider->get($class_name);
                $receiver_storage = $atomic_type->value === 'static'
                    && $static_class !== null
                    && strtolower($static_class) !== strtolower($class_name)
                    && $codebase->classlike_storage_provider->has($static_class)
                    ? $codebase->classlike_storage_provider->get($static_class)
                    : null;
                $template_names = array_keys($storage->template_types ?? []);
                $type_params = $atomic_type->type_params;
                $types_of_the_object = $atomic_type->type_params;
                $projections = $atomic_type->getProjections();

                foreach ($atomic_type->extra_types as $extra_type) {
                    $types_of_the_object[] = new Union([$extra_type]);
                }

                foreach ($type_params as $offset => $type_param) {
                    $template = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

                    if ($template instanceof TTemplateParam
                        && !$template->extra_types
                        && str_starts_with($template->defining_class, 'fn-')
                        && isset($template_names[$offset])
                        && $atomic_type->getProjection($offset) === null
                        && !self::isPartOfAnother($template, $types_of_the_object)
                    ) {
                        $is_given_nothing = self::isGivenNothing(
                            $statements_analyzer,
                            $callee,
                            $template,
                            $template_result,
                        );
                        $is_invariant = self::isInvariantTemplate(
                            $storage,
                            $offset,
                            $template_names[$offset],
                            $receiver_storage,
                        );

                        // a covariant type argument fits any wider type as it is, but takes no value if it is `never`
                        if ((!$is_invariant && !$is_given_nothing)
                            || !self::isOpenToWidening(
                                $statements_analyzer,
                                $stmt,
                                $callee,
                                $template,
                                $template_result,
                                $is_given_nothing,
                            )
                        ) {
                            continue;
                        }

                        if (!self::isUnconstrainableTemplate(
                            $codebase,
                            $storage,
                            $template_names[$offset],
                            $receiver_storage,
                        )) {
                            $type_params[$offset] = self::getTypeVariable(
                                $statements_analyzer,
                                $stmt,
                                $callee,
                                $template,
                                $template_result,
                                $is_given_nothing,
                                $receiver_storage !== null
                                    ? ClassTemplateParamCollector::getExtendedType(
                                        $receiver_storage,
                                        $storage->name,
                                        $template_names[$offset],
                                    )
                                    : null,
                            );
                            $opened = true;
                        } elseif ($is_invariant && !self::getUpperBound(
                            $statements_analyzer,
                            self::getArgs($stmt),
                            self::getParams($statements_analyzer, $callee),
                            $template,
                            MethodCallReturnTypeFetcher::withCallerStaticResolved($template_result),
                        )) {
                            $projections[$offset] = TypeArgumentProjection::Inferred;
                            $opened = true;
                        }
                    }
                }

                $atomic_type = $atomic_type->setTypeParams($type_params)->setProjections($projections);
            }

            $atomic_types[] = $atomic_type;
        }

        return self::withoutMissingValues(
            $opened ? $return_type->setTypes($atomic_types) : $return_type,
            $template_result,
            $codebase,
        );
    }

    /**
     * The return type without the templates the call was given nothing for ({@see TemplateBound::$is_missing}), where
     * that leaves a type: `V|T` is `V`. Without any value of the template ({@see TemplateBound::$has_no_value}),
     * `T|null` is `null`, `list<T>` is empty and `Box<T>` is a `Box<never>` too. Elsewhere (`T`, `array{item: T}`,
     * `Closure(): T`) the call returns a value anyway: one of the bound.
     *
     * @param bool $may_be_empty whether the type is one an array or an object may hold nothing of
     * @psalm-capabilities read-props
     */
    private static function withoutMissingValues(
        Union $type,
        TemplateResult $template_result,
        Codebase $codebase,
        bool $may_be_empty = false,
    ): Union {
        if (!array_any(
            $type->getTemplateTypes(),
            static fn(TTemplateParam $template): bool => self::isMissing($template, $template_result),
        )) {
            return $type;
        }

        $atomic_types = [];
        $missing_templates = [];
        $strip = static fn(Union $inner_type, bool $may_be_empty = false): Union => self::withoutMissingValues(
            $inner_type,
            $template_result,
            $codebase,
            $may_be_empty,
        );

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam && self::isMissing($atomic_type, $template_result)) {
                if (!self::hasNoValue($atomic_type, $template_result)) {
                    $missing_templates[] = $atomic_type;
                }

                continue;
            }

            if ($atomic_type instanceof TConditional) {
                $atomic_type = $atomic_type->setTypes(
                    null,
                    null,
                    $strip($atomic_type->if_type),
                    $strip($atomic_type->else_type),
                );
            } elseif ($atomic_type instanceof TKeyedArray) {
                // with an item the call returns anyway (`non-empty-list<T>`), the others may be of the bound too
                $may_hold_nothing = !array_any(
                    $atomic_type->properties,
                    static fn(Union $item): bool => !$item->possibly_undefined
                        && self::holdsOnlyMissingValues($item, $template_result),
                );
                $fallback_params = $atomic_type->fallback_params;
                $atomic_type = $atomic_type->withItems(
                    array_map(
                        static fn(Union $item): Union => $strip($item, $may_hold_nothing && $item->possibly_undefined),
                        $atomic_type->properties,
                    ),
                    $fallback_params === null ? null : [
                        $strip($fallback_params[0], $may_hold_nothing),
                        $strip($fallback_params[1], $may_hold_nothing),
                    ],
                );
            } elseif ($atomic_type instanceof TArray || $atomic_type instanceof TIterable) {
                $may_hold_nothing = !$atomic_type instanceof TNonEmptyArray;
                $atomic_type = $atomic_type->setTypeParams([
                    $strip($atomic_type->type_params[0], $may_hold_nothing),
                    $strip($atomic_type->type_params[1], $may_hold_nothing),
                ]);
            } elseif ($atomic_type instanceof TGenericObject) {
                $type_params = $atomic_type->type_params;

                foreach ($type_params as $offset => $type_param) {
                    // an object taking values of the template takes any of its bound
                    if (!$atomic_type->isContravariantArgument($offset, $codebase)) {
                        $type_params[$offset] = $strip($type_param, true);
                    }
                }

                $atomic_type = $atomic_type->setTypeParams($type_params);
            } elseif (($atomic_type instanceof TClosure || $atomic_type instanceof TCallable)
                && $atomic_type->return_type !== null
            ) {
                $atomic_type = $atomic_type->replace($atomic_type->params, $strip($atomic_type->return_type));
            }

            $atomic_types[] = $atomic_type;
        }

        // `T|null` and `T|false` are the value the call is about or none
        if (array_all(
            $atomic_types,
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TNull || $atomic_type instanceof TFalse,
        )) {
            $atomic_types = [...$atomic_types, ...$missing_templates];
        }

        if ($atomic_types === []) {
            return $may_be_empty ? $type->setTypes([new TNever()]) : $type;
        }

        return $type->setTypes($atomic_types);
    }

    /**
     * @psalm-mutation-free
     */
    private static function holdsOnlyMissingValues(Union $type, TemplateResult $template_result): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TTemplateParam
                && self::hasNoValue($atomic_type, $template_result),
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function isMissing(TTemplateParam $template, TemplateResult $template_result): bool
    {
        $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

        return $bounds !== []
            && array_all(
                $bounds,
                static fn(TemplateBound $bound): bool => $bound->from_template_free_argument && $bound->is_missing,
            );
    }

    /**
     * @psalm-mutation-free
     */
    private static function hasNoValue(TTemplateParam $template, TemplateResult $template_result): bool
    {
        $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

        return $bounds !== []
            && array_all(
                $bounds,
                static fn(TemplateBound $bound): bool => $bound->from_template_free_argument && $bound->has_no_value,
            );
    }

    /**
     * The receiver of a method call whose result shares an inferred type argument (TypeArgumentProjection::Inferred)
     * with it (`Deck<TKey, R>` for a `Deck<TKey, TValue>`): a type variable stands for the argument in both, so that
     * widening the one widens the other, which may hold the same objects. An immutable receiver keeps its own.
     *
     * @param list<string> $method_names
     * @return array{Union, Union}|null the receiver the method is called on and the one known after the call, null if
     *                                  the result shares nothing with it
     */
    public static function openReceiver(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Union $receiver_type,
        array $method_names,
    ): ?array {
        $codebase = $statements_analyzer->codebase;
        $called_types = [];
        $known_types = [];
        $opened = false;

        foreach ($receiver_type->getAtomicTypes() as $atomic_type) {
            $known_type = $atomic_type;

            if ($atomic_type instanceof TGenericObject
                && in_array(TypeArgumentProjection::Inferred, $atomic_type->getProjections(), true)
                && $codebase->classlike_storage_provider->has($atomic_type->value)
            ) {
                $storage = $codebase->classlike_storage_provider->get($atomic_type->value);
                $shared_templates = self::getTemplatesSharedWithResult($codebase, $storage, $method_names);
                $type_params = $atomic_type->type_params;
                $template_result = new TemplateResult([], []);

                foreach (array_keys($storage->template_types ?? []) as $offset => $template_name) {
                    if (!isset($type_params[$offset])) {
                        break;
                    }

                    if (isset($shared_templates[$template_name])
                        && $atomic_type->getProjection($offset) === TypeArgumentProjection::Inferred
                    ) {
                        $constraint = TemplateInferredTypeReplacer::replace(
                            $storage->template_types[$template_name][$storage->name] ?? Type::getMixed(),
                            $template_result,
                            $codebase,
                        );
                        $type_params[$offset] = self::getVariableOfCall(
                            $statements_analyzer,
                            $stmt,
                            $storage->name,
                            $template_name,
                            [new TemplateBound($type_params[$offset])],
                            null,
                            $constraint,
                            is_given_nothing: false,
                        );
                        $opened = true;
                    }

                    $template_result->lower_bounds[$template_name][$storage->name]
                        = [new TemplateBound($type_params[$offset])];
                }

                $atomic_type = $atomic_type->setTypeParams($type_params);

                if (!$storage->isMutationFree()) {
                    $known_type = $atomic_type;
                }
            }

            $called_types[] = $atomic_type;
            $known_types[] = $known_type;
        }

        return $opened ? [$receiver_type->setTypes($called_types), $receiver_type->setTypes($known_types)] : null;
    }

    /**
     * The templates of the class that an invariant type argument of an object one of its methods returns names
     *
     * @param list<string> $method_names
     * @return array<string, true>
     */
    private static function getTemplatesSharedWithResult(
        Codebase $codebase,
        ClassLikeStorage $storage,
        array $method_names,
    ): array {
        $shared_templates = [];

        foreach ($method_names as $method_name) {
            $self_class = $storage->name;
            $return_type = $codebase->methods->getMethodReturnType(
                $codebase,
                new MethodIdentifier($storage->name, strtolower($method_name)),
                $self_class,
            );

            foreach ($return_type?->getAtomicTypes() ?? [] as $atomic_type) {
                if (!$atomic_type instanceof TGenericObject) {
                    continue;
                }

                $returned_class = in_array($atomic_type->value, ['static', 'self'], true)
                    ? $storage->name
                    : $atomic_type->value;

                if (!$codebase->classlike_storage_provider->has($returned_class)) {
                    continue;
                }

                $returned_storage = $codebase->classlike_storage_provider->get($returned_class);

                foreach ($atomic_type->type_params as $offset => $type_param) {
                    if ($returned_storage->getTemplateVariance($offset) === TemplateVariance::Invariant
                        && $atomic_type->getProjection($offset) === null
                    ) {
                        $shared_templates += NewAnalyzer::getMentionedClassTemplates($type_param, $storage);
                    }
                }
            }
        }

        return $shared_templates;
    }

    /**
     * The class of the returned object: for `static<R>`, the class the called method appears in (the one using the
     * trait, for a method of a trait), whose templates the type arguments are
     *
     * @psalm-capabilities read-props
     */
    private static function getClassName(
        Codebase $codebase,
        TGenericObject $atomic_type,
        FunctionLikeStorage|MethodIdentifier $callee,
    ): ?string {
        if ($atomic_type->value !== 'static') {
            return $atomic_type->value;
        }

        return $callee instanceof MethodIdentifier
            ? ($codebase->methods->getAppearingMethodId($callee) ?? $callee)->fq_class_name
            : null;
    }

    /**
     * Whether the template is invariant on the method's class or on a template of the `static` receiver
     * that maps to it through `@extends`.
     *
     * @psalm-mutation-free
     */
    private static function isInvariantTemplate(
        ClassLikeStorage $storage,
        int $offset,
        string $template_name,
        ?ClassLikeStorage $receiver_storage,
    ): bool {
        if ($storage->getTemplateVariance($offset) === TemplateVariance::Invariant) {
            return true;
        }

        if ($receiver_storage === null) {
            return false;
        }

        $mapped = self::getMappedReceiverTemplates($storage, $template_name, $receiver_storage);

        foreach (array_keys($receiver_storage->template_types ?? []) as $receiver_offset => $receiver_template) {
            if (isset($mapped[$receiver_template])
                && $receiver_storage->getTemplateVariance($receiver_offset) === TemplateVariance::Invariant
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a template of the method's class cannot be constrained on the returned object. For `static<...>`, a
     * subclass receiver may still constrain a template it passes on through `@extends`.
     *
     * @psalm-mutation-free
     */
    private static function isUnconstrainableTemplate(
        Codebase $codebase,
        ClassLikeStorage $storage,
        string $template_name,
        ?ClassLikeStorage $receiver_storage,
    ): bool {
        if (!isset(NewAnalyzer::getUnconstrainableTemplates($codebase, $storage)[$template_name])) {
            return false;
        }

        if ($receiver_storage === null) {
            return true;
        }

        $mapped = self::getMappedReceiverTemplates($storage, $template_name, $receiver_storage);

        return $mapped === []
            || array_diff_key($mapped, NewAnalyzer::getUnconstrainableTemplates($codebase, $receiver_storage)) === [];
    }

    /**
     * The templates of $receiver_storage that it passes on to $storage's $template_name
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private static function getMappedReceiverTemplates(
        ClassLikeStorage $storage,
        string $template_name,
        ClassLikeStorage $receiver_storage,
    ): array {
        $extended_type = $receiver_storage->template_extended_params[$storage->name][$template_name] ?? null;

        return $extended_type ? NewAnalyzer::getMentionedClassTemplates($extended_type, $receiver_storage) : [];
    }

    /**
     * @param array<Union> $types
     * @psalm-pure
     */
    private static function isPartOfAnother(TTemplateParam $template, array $types): bool
    {
        foreach ($types as $type) {
            if ($type->isSingleAtomic() && $type->getSingleAtomic() instanceof TTemplateParam) {
                continue;
            }

            if (self::namesTemplate($type, $template)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    public static function namesTemplate(Union $type, TTemplateParam $template): bool
    {
        return array_any(
            $type->getTemplateTypes(),
            static fn(TTemplateParam $named_template): bool => $named_template->param_name === $template->param_name
                && $named_template->defining_class === $template->defining_class,
        );
    }

    /**
     * Whether the template is of a parameter that the call gave no value for (`collect()`, `collect([])`). One that no
     * parameter names is for the caller to pick: it is `never`.
     */
    private static function isGivenNothing(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage|MethodIdentifier $callee,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): bool {
        return array_all(
            $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [],
            static fn(TemplateBound $bound): bool => $bound->from_template_free_argument
                || ($bound->type->isNever()
                    && $bound->equality_bound_classlike === null
                    && !$bound->from_constraint_fallback),
        ) && array_any(
            self::getParams($statements_analyzer, $callee),
            static fn(FunctionLikeParameter $param): bool => $param->type !== null
                && self::namesTemplate($param->type, $template),
        );
    }

    /**
     * Whether the call leaves the template open to any wider type: its arguments gave nothing else than values
     * for it, and the object returned is all the call gives it out in
     */
    private static function isOpenToWidening(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        TTemplateParam $template,
        TemplateResult $template_result,
        bool $is_given_nothing,
    ): bool {
        if (Capabilities::isPurityType($template->as)) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        if (!$is_given_nothing) {
            $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

            foreach ($bounds as $bound) {
                if (!$bound->isFromValue()) {
                    return false;
                }
            }

            if ($bounds === []
                || TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($bounds, $codebase)->hasMixed()
            ) {
                return false;
            }
        }

        $params = self::getParams($statements_analyzer, $callee);
        $args = self::getArgs($stmt);

        // what the callbacks of an unpacked argument take is not known
        foreach ($args as $offset => $arg) {
            if ($arg->unpack && self::isPartOfAnother($template, array_filter(array_map(
                static fn(FunctionLikeParameter $param): ?Union => $param->type,
                array_slice($params, min($offset, count($params) - 1)),
            )))) {
                return false;
            }
        }

        // `class-string<R>` names the type exactly
        $templates = [[$template->defining_class, $template->param_name]];

        if (!$is_given_nothing
            && (NewAnalyzer::isTemplateBoundThroughClassString($params, $templates)
                || NewAnalyzer::isTemplateBoundThroughKnownObject($statements_analyzer, $args, $params, $templates))
        ) {
            return false;
        }

        $out_types = array_map(static fn(FunctionLikeParameter $param): ?Union => $param->out_type, $params);

        if ($callee instanceof MethodIdentifier) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($callee) ?? $callee;

            if ($codebase->methods->hasStorage($declaring_method_id)) {
                $out_types[] = $codebase->methods->getStorage($declaring_method_id)->self_out_type;
            }
        }

        foreach ($out_types as $out_type) {
            if ($out_type !== null && self::namesTemplate($out_type, $template)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, PhpParser\Node\Arg>
     * @psalm-pure
     */
    private static function getArgs(PhpParser\Node\Expr $stmt): array
    {
        return $stmt instanceof PhpParser\Node\Expr\CallLike ? $stmt->getArgs() : [];
    }

    /**
     * @return list<FunctionLikeParameter>
     */
    private static function getParams(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage|MethodIdentifier $callee,
    ): array {
        return $callee instanceof MethodIdentifier
            ? $statements_analyzer->codebase->methods->getMethodParams($callee, $statements_analyzer)
            : $callee->params;
    }

    /**
     * @param ?Union $receiver_type what the class `static` stands for gives the template of the method's class
     */
    private static function getTypeVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        TTemplateParam $template,
        TemplateResult $template_result,
        bool $is_given_nothing,
        ?Union $receiver_type,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $args = self::getArgs($stmt);
        $params = self::getParams($statements_analyzer, $callee);
        $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class]
            ?? [new TemplateBound(Type::getNever())];
        $template_result = MethodCallReturnTypeFetcher::withCallerStaticResolved($template_result);
        $arg_bounds = TemplateStandinTypeReplacer::getMostSpecificBounds(
            $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? $bounds,
        );

        // the bound of the template is not a value the object holds: it is what the variable is read as without any
        if ($is_given_nothing) {
            $arg_bounds = self::hasNoValue($template, $template_result)
                ? [new TemplateBound(Type::getNever())]
                : array_values(array_filter(
                    $arg_bounds,
                    static fn(TemplateBound $bound): bool => $bound->type->isNever(),
                ));
        }

        $arg_upper_bound = self::getUpperBound($statements_analyzer, $args, $params, $template, $template_result);
        $constraint = TemplateInferredTypeReplacer::replace($template->as, $template_result, $codebase);

        // `Models::make()` only takes what the template of `Models` does, though `make()` is declared for any type
        $receiver_template = $is_given_nothing && $receiver_type?->isSingleAtomic()
            ? $receiver_type->getSingleAtomic()
            : null;

        if ($receiver_template instanceof TTemplateParam && !$receiver_template->as->hasTemplate()) {
            $constraint = Type::intersectUnionTypes($constraint, $receiver_template->as, $codebase) ?? $constraint;
        }

        // the class of the object may accept more than the template does (`Collection<object>` for an `R of Animal`)
        if (!$arg_upper_bound && !$constraint->isMixed() && !$template->as->hasTemplate()) {
            $arg_upper_bound = new TemplateBound($constraint);
        }

        return self::getVariableOfCall(
            $statements_analyzer,
            $stmt,
            $template->defining_class,
            $template->param_name,
            $arg_bounds,
            $arg_upper_bound,
            $constraint,
            $is_given_nothing,
        );
    }

    /**
     * A call made on each type of a union, or analyzed again in a loop, gives the same variable for the same types:
     * a new one each time would add a type to the union it is called on (`$query = $query->map(...)`). The object of
     * the next pass over a loop doesn't have what the last one was given later, so it takes a new variable, unless the
     * call is made on the last one.
     *
     * @param list<TemplateBound> $bounds none if the call was given nothing for the template
     */
    private static function getVariableOfCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        string $defining_class,
        string $template_name,
        array $bounds,
        ?TemplateBound $upper_bound,
        Union $constraint,
        bool $is_given_nothing,
    ): Union {
        $bound_ids = array_map(static fn(TemplateBound $bound): string => $bound->type->getId(), $bounds);
        $key = $stmt->getStartFilePos() . ':' . $stmt->getEndFilePos()
            . ':' . $defining_class . ':' . $template_name
            . ':' . implode('&', $bound_ids)
            . ':' . ($upper_bound?->type->getId() ?? '') . ':' . $constraint->getId();

        $tracker = $statements_analyzer->type_variable_tracker;
        $variable = $tracker->call_variables[$key] ?? null;

        if ($variable === null
            || (self::hasLaterValues($variable)
                && ($is_given_nothing || !self::isCalledOn($statements_analyzer, $stmt, $variable)))
        ) {
            $variable = $tracker->call_variables[$key] = NewAnalyzer::mintTypeVariable(
                $statements_analyzer,
                $stmt,
                $bounds,
                $upper_bound,
                $constraint,
                bound_through_class_string: false,
                from_call: true,
            );
        }

        return $variable;
    }

    /**
     * Whether the receiver of the call, or of one it is chained to, has the variable as a type argument
     *
     * @psalm-capabilities read-props
     */
    private static function isCalledOn(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Union $variable,
    ): bool {
        while ($stmt instanceof PhpParser\Node\Expr\MethodCall) {
            $stmt = $stmt->var;

            foreach ($statements_analyzer->node_data->getType($stmt)?->getAtomicTypes() ?? [] as $atomic_type) {
                foreach ($atomic_type instanceof TGenericObject ? $atomic_type->type_params : [] as $type_param) {
                    if ($type_param->equals($variable)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    private static function hasLaterValues(Union $variable): bool
    {
        $type_variable = $variable->getSingleAtomic();

        return $type_variable instanceof TTypeVariable
            && $type_variable->bounds !== null
            && count($type_variable->bounds->lower_bounds) > $type_variable->bounds->initial_lower_bound_count;
    }

    /**
     * What the arguments let the template take at most. The parameter of a closure was narrowed to what the other
     * arguments bound the template to, which doesn't limit it: `fn(Animal $a)` still takes any `Animal` after a `Dog`.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $params
     */
    private static function getUpperBound(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $params,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): ?TemplateBound {
        $codebase = $statements_analyzer->codebase;
        $template_result = clone $template_result;
        $template_result->upper_bounds = [];

        foreach ($args as $offset => $arg) {
            $param_type = ArgumentsAnalyzer::getParamOfArg($params, $arg, $offset)?->type;
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if (!$param_type || !$arg_type) {
                continue;
            }

            $declared_types = [];

            foreach ($arg_type->getAtomicTypes() as $atomic_type) {
                if (($atomic_type instanceof TClosure || $atomic_type instanceof TCallable)
                    && $atomic_type->params !== null
                ) {
                    $atomic_type = $atomic_type->replace(array_map(
                        static fn(FunctionLikeParameter $param): FunctionLikeParameter
                            => $param->type_inferred && $param->signature_type
                                ? $param->setType($param->signature_type)
                                : $param,
                        $atomic_type->params,
                    ), $atomic_type->return_type);
                }

                $declared_types[] = $atomic_type;
            }

            TemplateStandinTypeReplacer::fillTemplateResult(
                $param_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $arg_type->setTypes($declared_types),
                $offset,
                replace: false,
            );
        }

        return $template_result->upper_bounds[$template->param_name][$template->defining_class] ?? null;
    }
}

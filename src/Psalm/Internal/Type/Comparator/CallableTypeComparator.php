<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Variable;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\MethodComparator;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallableStringResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundInference;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_find;
use function array_intersect_key;
use function array_key_last;
use function array_slice;
use function assert;
use function count;
use function end;
use function explode;
use function in_array;
use function is_numeric;
use function ltrim;
use function max;
use function range;
use function str_contains;
use function str_starts_with;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class CallableTypeComparator
{
    /**
     * @param  TCallable|TClosure   $container_type_part
     */
    public static function isContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        // the params and the return type are compared into this result, which is not one created for them
        $atomic_comparison_result = $atomic_comparison_result?->stopRecordingReasons();

        if ($input_type_part instanceof TCallableObject && $input_type_part->callable !== null) {
            // a callable object of known signature is checked like that signature
            $input_type_part = $input_type_part->callable;
        } elseif ($input_type_part instanceof TKeyedArray
            && $input_type_part->is_callable
            && ($resolved_callable = self::getCallableFromAtomic(
                $codebase,
                $input_type_part,
                $container_type_part instanceof TCallable ? $container_type_part : null,
            )) instanceof TCallable
        ) {
            // a callable shape whose method is known, e.g. `callable-list{Foo::class, 'bar'}`, is checked like that
            // method
            $input_type_part = $resolved_callable;
        } elseif ($input_type_part->isCallableType()
            && !$input_type_part instanceof TCallable
            && !$input_type_part instanceof TClosure
        ) {
            // its __invoke(), or the function or method a callable-string or callable-array names, is unknown, so it
            // may be impure
            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                (new TCallable())->purity,
                $container_type_part->purity,
            )) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            return true;
        }
        assert($input_type_part instanceof TClosure || $input_type_part instanceof TCallable);

        if ($input_type_part instanceof TClosure
            && $input_type_part->callable_id !== null
            && $container_type_part->params !== null
            && !str_contains($input_type_part->callable_id, '::')
            && !$codebase->functions->hasStubbedFunction($input_type_part->callable_id)
            && count(InternalCallMapHandler::getCallablesFromCallMap($input_type_part->callable_id) ?? []) > 1
        ) {
            // A first-class callable of a builtin with several signatures fits when the signature that
            // takes the parameters of the expected callable does, as a string callable does (#18377)
            $matching_callable = self::getCallableFromCallMap(
                $codebase,
                $input_type_part->callable_id,
                $container_type_part,
                null,
            );
            // Keep the Closure so its arity and purity are still checked
            $input_type_part = $input_type_part->replace(
                $matching_callable->params,
                $matching_callable->return_type,
            );
        }

        if ($input_type_part->templates !== null || $container_type_part->templates !== null) {
            return self::isGenericCallableContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $atomic_comparison_result,
            );
        }

        // a callable needing fewer capabilities fits where more are allowed, never the reverse
        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $input_type_part->purity,
            $container_type_part->purity,
        )) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        $input_params = $input_type_part->params;
        $container_params = $container_type_part->params;

        if ($container_params !== null && $input_params === null) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
            }

            return false;
        }

        // Fixed-arity builtins reject excess arguments, including through a variadic callable signature.
        if ($input_type_part->callable_id !== null
            && $input_params !== null
            && $container_params !== null
            && $container_params !== []
            && ((end($container_params)->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
                || ($input_type_part instanceof TClosure && count($container_params) > count($input_params)))
            && ($input_params === [] || (end($input_params)->flags & FunctionLikeParameter::IS_VARIADIC) === 0)
            && self::shouldCheckBuiltinArity($codebase, $input_type_part->callable_id)
        ) {
            return false;
        }

        if ($input_params !== null && $container_params !== null) {
            foreach ($input_params as $i => $input_param) {
                $container_param = CallableTemplates::getParamAt($container_params, $i);

                if (!$container_param) {
                    if (($input_param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 || ($input_param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0) {
                        break;
                    }

                    return false;
                }

                // a callee that takes the argument by reference can't be called with a value: it is a subtype all the
                // same, and reported where the type is checked
                if (($input_param->flags & FunctionLikeParameter::BY_REF) !== 0 && ($container_param->flags & FunctionLikeParameter::BY_REF) === 0 && $atomic_comparison_result) {
                    $atomic_comparison_result->callable_by_reference_mismatch = true;
                }

                // a callable that may be called without the parameter must not require it
                if ($codebase->config->strict_optional_callable_params
                    && ($container_param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0
                    && ($input_param->flags & FunctionLikeParameter::IS_OPTIONAL) === 0
                    && ($input_param->flags & FunctionLikeParameter::IS_VARIADIC) === 0
                ) {
                    return false;
                }

                // a variadic parameter takes all the arguments left
                $passed_params = ($input_param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
                    ? [$container_param, ...array_slice($container_params, $i + 1)]
                    : [$container_param];

                foreach ($passed_params as $passed_param) {
                    if (!self::isParamContainedBy($codebase, $passed_param, $input_param, $atomic_comparison_result)) {
                        return false;
                    }
                }
            }
        }

        if (isset($container_type_part->return_type)) {
            if (!isset($input_type_part->return_type)) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                    $atomic_comparison_result->type_coerced_from_mixed = true;
                }

                return false;
            }

            $input_return = $input_type_part->return_type;

            if ($input_return->isVoid() && $container_type_part->return_type->isNullable()) {
                return true;
            }

            if (!$container_type_part->return_type->isVoid()
                && !UnionTypeComparator::isContainedBy(
                    $codebase,
                    $input_return,
                    $container_type_part->return_type,
                    $input_return->ignore_nullable_issues,
                    $input_return->ignore_falsable_issues,
                    $atomic_comparison_result,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function shouldCheckBuiltinArity(Codebase $codebase, string $callable_id): bool
    {
        if (!InternalCallMapHandler::inCallMap($callable_id)) {
            return false;
        }

        if (!str_contains($callable_id, '::')) {
            return true;
        }

        // An instance method may dispatch to a user implementation of the declared method.
        $method = MethodIdentifier::fromMethodIdReference($callable_id);
        if (!$codebase->classlike_storage_provider->has($method->fq_class_name)) {
            return false;
        }

        $class = $codebase->classlike_storage_provider->get($method->fq_class_name);
        $storage = $class->methods[$method->method_name] ?? null;
        return ($class->flags & ClassLikeStorage::FINAL) !== 0 || ($storage !== null && (($storage->flags & FunctionLikeStorage::FINAL) !== 0 || ($storage->flags & FunctionLikeStorage::IS_STATIC) !== 0));
    }

    /**
     * Whether a callable fits where another is expected, when either declares templates: it has to fit each call
     * the expected callable allows, with each number of arguments from the required ones to all. The templates of the
     * expected callable are rigid, as the callable given must work for any type they allow; if the callable given is
     * generic, those the arguments of the call don't choose stand for their defaults or bounds. The templates of the
     * callable given are inferred from what the expected one passes it, as in a call.
     */
    private static function isGenericCallableContainedBy(
        Codebase $codebase,
        TClosure|TCallable $input_type_part,
        TClosure|TCallable $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        $required_count = 0;

        foreach ($container_type_part->params ?? [] as $offset => $container_param) {
            $input_param = $input_type_part->params[$offset] ?? null;

            // a call may leave out an optional or variadic parameter, which the callable given must allow
            if ((($container_param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($container_param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0)
                && $input_param !== null
                && ($input_param->flags & FunctionLikeParameter::IS_OPTIONAL) === 0
                && ($input_param->flags & FunctionLikeParameter::IS_VARIADIC) === 0
            ) {
                return false;
            }

            if ($offset === $required_count && ($container_param->flags & FunctionLikeParameter::IS_OPTIONAL) === 0 && ($container_param->flags & FunctionLikeParameter::IS_VARIADIC) === 0) {
                $required_count++;
            }
        }

        $container_params = $container_type_part->params ?? [];
        $max_count = count($container_params);

        // a variadic parameter takes as many arguments as the callable given has parameters
        if ($max_count > 0 && ($container_params[$max_count - 1]->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
            $max_count = max($max_count, count($input_type_part->params ?? []));
        }

        $compared = [];

        // each number of arguments may infer the templates differently; a call with fewer arguments of the same
        // instance passes fewer of the same parameters, so the comparison of more decides it
        for ($count = $max_count; $count >= $required_count; $count--) {
            $offsets = $count === 0 ? [] : range(0, $count - 1);
            $expected = CallableTemplates::rigid($codebase, $container_type_part, $input_type_part, $offsets);
            $expected_params = [];

            foreach ($offsets as $offset) {
                $expected_param = CallableTemplates::getParamAt($expected->params ?? [], $offset);
                assert($expected_param !== null);
                $expected_params[] = $expected_param;
            }

            $given = $input_type_part->templates === null
                ? $input_type_part
                : CallableTemplates::instantiateFor($codebase, $input_type_part, $expected_params);

            if ($given === null) {
                return false;
            }

            $key = $given->getId() . ' ' . $expected->getId();

            // an id abbreviates a long literal (`'aaa...'`): callables of such ids are compared each time
            if (isset($compared[$key]) && !str_contains($key, "...'")) {
                continue;
            }

            $compared[$key] = true;

            if ($expected->params !== null) {
                $expected = $expected->replace($expected_params, $expected->return_type);
            }

            if (!self::isContainedBy($codebase, $given, $expected, $atomic_comparison_result)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the callable given takes, as `$input_param`, what the expected one is passed as `$container_param`.
     *
     * Contravariant position: the container's type must be contained by the input's. Comparing them in this order
     * records any type-variable bound in the correct direction: `callable(`_0):_` against `callable(Item):_` records
     * `_0 <: Item`, which is exactly the constraint the value imposes.
     */
    private static function isParamContainedBy(
        Codebase $codebase,
        FunctionLikeParameter $container_param,
        FunctionLikeParameter $input_param,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        return !$container_param->type
            || $container_param->type->hasMixed()
            || UnionTypeComparator::isContainedBy(
                $codebase,
                $container_param->type,
                $input_param->type ?: Type::getMixed(),
                false,
                false,
                $atomic_comparison_result,
            );
    }

    /**
     * Whether a generic array could hold the keys 0 and 1 of a callable array
     *
     * @psalm-pure
     */
    public static function canKeysBeCallableArrayKeys(TArray $array): bool
    {
        $key_type = $array->type_params[0];

        return $key_type->hasInt()
            || $key_type->hasArrayKey()
            || $key_type->hasMixed()
            || $key_type->hasTemplate();
    }

    /**
     * The callable arrays among those of a shape that may have other items or lack one of the two: `array{A, string}`
     * for `array{0: A, 2?: int, ...<int, string>}`
     *
     * @return list<TKeyedArray>
     */
    public static function getPossibleCallableArrays(Codebase $codebase, TKeyedArray $shape): array
    {
        $callable_arrays = [];

        foreach ($shape->getDisjointMembers() as $member) {
            if (!$member instanceof TKeyedArray) {
                continue;
            }

            $class = self::getPossibleItemAt($codebase, $member, 0);
            $method = self::getPossibleItemAt($codebase, $member, 1);

            if ($class === null || $method === null) {
                continue;
            }

            foreach ($member->properties as $offset => $property) {
                if ($offset !== 0 && $offset !== 1 && !$property->possibly_undefined) {
                    continue 2;
                }
            }

            $pair = $member->withItems([$class, $method], null);

            if ($pair instanceof TKeyedArray
                && self::getCallableMethodIdFromTKeyedArray($pair, $codebase) !== 'not-callable'
            ) {
                $callable_arrays[] = $pair;
            }
        }

        return $callable_arrays;
    }

    private static function getPossibleItemAt(Codebase $codebase, TKeyedArray $shape, int $offset): ?Union
    {
        $item = $shape->properties[$offset] ?? null;

        if ($item === null
            && $shape->fallback_params !== null
            && UnionTypeComparator::isContainedBy(
                $codebase,
                Type::getInt(false, $offset),
                ArrayFetchAnalyzer::replaceTemplatesWithBounds($shape->fallback_params[0]),
            )
        ) {
            $item = $shape->fallback_params[1];
        }

        return $item?->setPossiblyUndefined(false);
    }

    public static function isNotExplicitlyCallableTypeCallable(
        Codebase $codebase,
        Atomic $input_type_part,
        TCallable $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        // the name of a function is neither empty nor numeric
        if ($input_type_part instanceof TLiteralString
            && ($input_type_part->value === '' || is_numeric($input_type_part->value))
        ) {
            return false;
        }

        if ($input_type_part instanceof TArray) {
            if ($input_type_part->type_params[1]->isMixed()
                || $input_type_part->type_params[1]->hasScalar()
            ) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced_from_mixed = true;
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            if (!$input_type_part->type_params[1]->hasString()) {
                return false;
            }

            // a generic array is never a callable array (those are keyed arrays)
            if ($atomic_comparison_result && self::canKeysBeCallableArrayKeys($input_type_part)) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($input_type_part instanceof TKeyedArray) {
            if (($expanded_pairs = self::expandUnionBoundClassStringPair($input_type_part)) !== null) {
                foreach ($expanded_pairs as $pair) {
                    if (!self::isNotExplicitlyCallableTypeCallable(
                        $codebase,
                        $pair,
                        $container_type_part,
                        $atomic_comparison_result,
                    )) {
                        return false;
                    }
                }

                return true;
            }

            $method_id = self::getCallableMethodIdFromTKeyedArray($input_type_part, $codebase);

            if ($method_id === 'not-callable') {
                if (!$atomic_comparison_result) {
                    return false;
                }

                foreach (self::getPossibleCallableArrays($codebase, $input_type_part) as $callable_array) {
                    if (self::isNotExplicitlyCallableTypeCallable(
                        $codebase,
                        $callable_array,
                        $container_type_part,
                        null,
                    )) {
                        $atomic_comparison_result->type_coerced = true;

                        if (array_any(
                            $callable_array->properties,
                            static fn(Union $item): bool => $item->hasMixed() || $item->hasScalar(),
                        )) {
                            $atomic_comparison_result->type_coerced_from_mixed = true;
                        }
                    }
                }

                return false;
            }

            if (!$method_id) {
                return true;
            }

            if (self::getDeclaringMethodId($codebase, $method_id) === null) {
                return false;
            }
        }

        $input_callable = self::getCallableFromAtomic(
            $codebase,
            $input_type_part,
            $container_type_part,
            null,
            null,
            true,
        );

        return !$input_callable
            || self::isContainedBy($codebase, $input_callable, $container_type_part, $atomic_comparison_result);
    }

    /**
     * The type of a method of an object, as what it returns or its callable (`[$box, 'set']`, an invokable `Box<int>`),
     * with the class templates bound by the object: by its type arguments, and by the arguments it gives the generic
     * classes it extends (`@extends Box<int>`). A class extending a generic class without saying so binds them to
     * `mixed`. A bare class with templates of its own leaves them in the type, where no argument binds them.
     */
    public static function bindReceiverTemplates(
        Codebase $codebase,
        Union $type,
        TNamedObject $receiver,
        MethodIdentifier $method_id,
    ): Union {
        $receiver_template_types = self::getReceiverTemplateTypes(
            $codebase,
            $receiver,
            $codebase->methods->getClassLikeStorageForMethod($method_id),
            $method_id->method_name,
        );

        return $receiver_template_types === null
            ? $type
            : self::replaceReceiverTemplates($codebase, $type, $receiver, $receiver_template_types);
    }

    /**
     * The class templates in the types of a method, as an object binds them; null when there are none
     *
     * @param lowercase-string $method_name
     * @return array<string, non-empty-array<string, Union>>|null
     */
    private static function getReceiverTemplateTypes(
        Codebase $codebase,
        TNamedObject $receiver,
        ClassLikeStorage $declaring_class_storage,
        string $method_name,
    ): ?array {
        if (!$codebase->classOrInterfaceOrEnumExists($receiver->value)) {
            return null;
        }

        $receiver_storage = $codebase->classlike_storage_provider->get($receiver->value);

        return ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $receiver_storage,
            $method_name,
            $receiver,
            !$receiver instanceof TGenericObject && ($receiver_storage->template_types ?? []) !== [],
        );
    }

    /**
     * @param array<string, non-empty-array<string, Union>> $receiver_template_types
     */
    private static function replaceReceiverTemplates(
        Codebase $codebase,
        Union $type,
        TNamedObject $receiver,
        array $receiver_template_types,
    ): Union {
        // what the method returns from a `Box<*>` is as unknown as the receiver, and the parameters of the callable,
        // which the replacement reads from the other side, are never
        $receiver_template_result = new TemplateResult([], $receiver_template_types);
        ClassTemplateParamCollector::markStarBindings(
            $receiver_template_result,
            $codebase,
            $codebase->classlike_storage_provider->get($receiver->value),
            $receiver,
            $receiver_template_types,
        );

        return TemplateInferredTypeReplacer::replace($type, $receiver_template_result, $codebase);
    }

    private static function replaceTemplates(
        Codebase $codebase,
        TCallable $callable,
        TemplateResult $template_result,
    ): TCallable {
        $replaced = TemplateInferredTypeReplacer::replace(
            new Union([$callable]),
            $template_result,
            $codebase,
        )->getSingleAtomic();

        return $replaced instanceof TCallable ? $replaced : $callable;
    }

    /**
     * The method declaring a method, `@method` ones included, which are called through __call() or __callStatic()
     *
     * @psalm-capabilities read-props
     */
    private static function getDeclaringMethodId(Codebase $codebase, MethodIdentifier $method_id): ?MethodIdentifier
    {
        $class_name = $codebase->classlikes->getUnAliasedName($method_id->fq_class_name);

        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);
        $method_name = $method_id->method_name;

        return $codebase->methods->getDeclaringMethodId($method_id, true)
            ?? $class_storage->magic?->declaring_pseudo_static_method_ids[$method_name]
            // a plugin can add a `@method` without its declaring id
            ?? (isset($class_storage->magic?->pseudo_methods[$method_name])
                || isset($class_storage->magic?->pseudo_static_methods[$method_name])
                    ? $method_id
                    : null);
    }

    /**
     * The signature of `"self::method"` or `["parent", "method"]`, called on the class the code is in
     */
    public static function getRelativeCallable(
        Codebase $codebase,
        Atomic $callback,
        ?TCallable $container_type_part,
        ?string $self_class,
    ): ?TCallable {
        if ($callback instanceof TLiteralString) {
            $parts = explode('::', $callback->value);
        } elseif ($callback instanceof TKeyedArray) {
            $parts = [];

            foreach ($callback->properties as $property) {
                $parts[] = $property->isSingleStringLiteral() ? $property->getSingleStringLiteral()->value : '';
            }
        } else {
            return null;
        }

        if ($self_class === null
            || count($parts) !== 2
            || !in_array(strtolower($parts[0]), ['self', 'static', 'parent'], true)
        ) {
            return null;
        }

        $class_name = CallableStringResolver::getClassInScope($codebase, $parts[0], $self_class);

        if ($class_name === null) {
            return null;
        }

        return self::getCallableFromMethodId(
            $codebase,
            new MethodIdentifier($class_name, strtolower($parts[1])),
            $container_type_part,
            new TNamedObject($self_class, true),
            false,
        );
    }

    /**
     * The signature of a method, `@method` ones included, called on `$receiver` or on its class. The templates of the
     * method are left in it when no container is given to infer them
     *
     * @param bool $exact_static whether `static` is the class itself, as for `[C::class, 'm']`, not a subclass of it
     * @param bool $keep_conditional_types whether the conditional types, and the templates generated for the
     *     parameters they depend on, are left for the call of the callable to resolve
     */
    public static function getCallableFromMethodId(
        Codebase $codebase,
        MethodIdentifier $method_id,
        ?TCallable $container_type_part,
        ?TNamedObject $receiver,
        bool $exact_static,
        bool $keep_conditional_types = false,
    ): ?TCallable {
        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            return null;
        }

        try {
            $declaring_method_id = self::getDeclaringMethodId($codebase, $method_id) ?? $method_id;
            $method_storage = $codebase->methods->getTraitMethodInClass($method_id)
                ?? $codebase->methods->getStorage($declaring_method_id, true);
            $is_pseudo_method = !$codebase->methods->hasStorage($declaring_method_id);
            $declaring_class_storage = $is_pseudo_method
                ? $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)
                : $codebase->methods->getClassLikeStorageForMethod($declaring_method_id);

            $static_class = $method_id->fq_class_name;
            $static_class_storage = $codebase->classlike_storage_provider->get($static_class);
            // `self` is the class the method appears in: the one using the trait, for a trait method
            $self_class = $is_pseudo_method
                ? MethodComparator::getSelfStorage($codebase, $declaring_class_storage, $static_class_storage)->name
                : ($codebase->methods->getAppearingMethodId($method_id) ?? $declaring_method_id)->fq_class_name;
            $exact_static = $exact_static || ($static_class_storage->flags & ClassLikeStorage::FINAL) !== 0;
            $self_parent_class = $codebase->classlike_storage_provider->has($self_class)
                ? $codebase->classlike_storage_provider->get($self_class)->parent_class
                : null;

            $return_type = $method_storage->return_type
                ? TypeExpander::expandUnion(
                    $codebase,
                    $method_storage->return_type,
                    $self_class,
                    $static_class,
                    $self_parent_class,
                    true,
                    false,
                    $exact_static,
                )
                : null;

            $class_template_types = $declaring_class_storage->template_types ?? [];
            $receiver_template_types = $receiver !== null
                ? self::getReceiverTemplateTypes(
                    $codebase,
                    $receiver,
                    $declaring_class_storage,
                    $method_id->method_name,
                )
                : null;
            $bound_class_template_types = $class_template_types;

            foreach ($class_template_types as $template_name => $bounds) {
                $bound_class_template_types[$template_name]
                    = array_intersect_key($receiver_template_types[$template_name] ?? [], $bounds) + $bounds;
            }

            $callable = new TCallable(
                // the parameters an override leaves undocumented are those of the method it overrides
                $is_pseudo_method ? $method_storage->params : $codebase->methods->getMethodParams($method_id),
                $return_type,
                $method_storage->getWorstCaseCapabilities($bound_class_template_types),
                callable_id: $is_pseudo_method ? null : strtolower((string) $declaring_method_id),
            );

            if ($receiver !== null && $receiver_template_types !== null) {
                $bound_callable = self::replaceReceiverTemplates(
                    $codebase,
                    new Union([$callable]),
                    $receiver,
                    $receiver_template_types,
                )->getSingleAtomic();

                if ($bound_callable instanceof TCallable) {
                    $callable = $bound_callable;
                }
            }

            $method_template_types = $method_storage->template_types ?? [];
            $callable = self::withoutPurityTemplates(
                $callable,
                $method_template_types + $class_template_types,
                $codebase,
            );

            // Resolve method-level templates against the expected callable shape, so
            // `[Id::class, 'id']` with `@template B` matches `callable(int): int` etc.
            if ($method_template_types !== [] && $container_type_part !== null) {
                $callable = self::inferMethodTemplates(
                    $codebase,
                    $callable,
                    $method_template_types,
                    $container_type_part,
                    (string) $method_id,
                );
            }

            // the templates no call of the callable binds are resolved: those generated for the parameters, and those a
            // trait method inherits in the class, which the method `callable_id` names doesn't declare
            $declared_template_types = $is_pseudo_method
                ? $method_template_types
                : $codebase->methods->getStorage($declaring_method_id)->template_types ?? [];
            $resolved_templates = array_filter(
                $method_template_types,
                static fn(string $template_name): bool => !isset($declared_template_types[$template_name])
                    || (!$keep_conditional_types && str_starts_with($template_name, 'TGeneratedFromParam')),
                ARRAY_FILTER_USE_KEY,
            );

            if ($resolved_templates !== []) {
                $callable = self::replaceTemplates(
                    $codebase,
                    $callable,
                    new TemplateResult([], $resolved_templates),
                );
            }

            // the types the templates were bound to may name `self` or `static`
            $expanded_callable = TypeExpander::expandUnion(
                $codebase,
                new Union([$callable]),
                $self_class,
                $static_class,
                $self_parent_class,
                true,
                !$keep_conditional_types,
                $exact_static,
            )->getSingleAtomic();

            return $expanded_callable instanceof TCallable ? $expanded_callable : $callable;
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * The object of a `[$object, 'method']` pair that binds the class templates in the signature of the method
     *
     * @psalm-capabilities read-props
     */
    private static function getReceiverOfPair(
        Codebase $codebase,
        ?Atomic $object,
        string $method_name,
    ): ?TNamedObject {
        // a receiver of a template type is the type it is bound by
        if ($object instanceof TTemplateParam && $object->as->isSingleAtomic()) {
            $object = $object->as->getSingleAtomic();
        }

        if (!$object instanceof TNamedObject) {
            return null;
        }

        if ($object->getIntersectionTypes() === []) {
            return $object;
        }

        // of an intersection, the receiver is the member that has the method. Where several do, their
        // signatures may differ, so only a generic first member binds
        $suppliers = [];

        foreach ([$object, ...$object->getIntersectionTypes()] as $member) {
            if ($member instanceof TNamedObject && self::classHasMethod($codebase, $member->value, $method_name)) {
                $suppliers[] = $member;
            }
        }

        if (count($suppliers) === 1) {
            return $suppliers[0];
        }

        return $suppliers === [] || $object instanceof TGenericObject ? $object : null;
    }

    /**
     * The templates of a method passed as a callable take the types of the expected callable: those of its return
     * type, and the types its params are called with for a template only the params name
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     */
    private static function inferMethodTemplates(
        Codebase $codebase,
        TCallable $callable,
        array $method_template_types,
        TCallable $container_type_part,
        string $method_id,
    ): TCallable {
        $template_result = new TemplateResult($method_template_types, []);

        TemplateStandinTypeReplacer::fillTemplateResult(
            new Union([$callable]),
            $template_result,
            $codebase,
            null,
            new Union([$container_type_part]),
        );

        // the params bound their templates from above
        $param_template_result = new TemplateResult($method_template_types, []);

        TemplateStandinTypeReplacer::fillTemplateResult(
            new Union([$callable]),
            $param_template_result,
            $codebase,
            null,
            new Union([$container_type_part]),
            null,
            null,
            null,
            false,
        );

        foreach ($param_template_result->upper_bounds as $template_name => $upper_bounds) {
            foreach ($upper_bounds as $defining_id => $upper_bound) {
                // a type outside the template's bound is not one the method takes
                if (isset($method_template_types[$template_name][$defining_id])
                    && !isset($template_result->lower_bounds[$template_name][$defining_id])
                    && UnionTypeComparator::isContainedBy(
                        $codebase,
                        $upper_bound->type,
                        $method_template_types[$template_name][$defining_id],
                    )
                ) {
                    $template_result->lower_bounds[$template_name][$defining_id] = [
                        new TemplateBound($upper_bound->type),
                    ];
                }
            }
        }

        return self::replaceTemplates(
            $codebase,
            $callable,
            // a call of the method joins the lower bound of a template with what it infers
            TemplateLowerBoundInference::preview($codebase, $template_result, $method_id, true, of_callable: true),
        );
    }

    /**
     * The type an object shape or an iterable is called as, among those it is intersected with: a callable with a
     * signature, else a class with __invoke(), else a callable without a signature
     */
    public static function getCalledMember(
        Codebase $codebase,
        TObjectWithProperties|TIterable $type,
    ): TNamedObject|TCallableObject|null {
        $callable = $type->getCallableMember();

        if ($callable instanceof TClosure || $callable?->callable !== null) {
            return $callable;
        }

        return array_find(
            $type->extra_types,
            static fn(Atomic $extra_type): bool => $extra_type instanceof TNamedObject
                && self::getInvokeMember($codebase, $extra_type) !== null,
        ) ?? $callable;
    }

    public static function getCallableFromAtomic(
        Codebase $codebase,
        Atomic $input_type_part,
        ?TCallable $container_type_part = null,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Context $context = null,
        bool $expand_callable = false,
    ): TCallable|TClosure|null {
        if ($input_type_part instanceof TObjectWithProperties) {
            $input_type_part = self::getCalledMember($codebase, $input_type_part) ?? $input_type_part;
        }

        if ($input_type_part instanceof TCallable || $input_type_part instanceof TClosure) {
            return $input_type_part;
        }

        // `object&callable(int): string`
        if ($input_type_part instanceof TCallableObject && $input_type_part->callable !== null) {
            return $input_type_part->callable;
        }

        if ($input_type_part instanceof TLiteralString && $input_type_part->value) {
            $callable_id = CallableStringResolver::getId($codebase, $input_type_part->value);

            if ($callable_id instanceof MethodIdentifier) {
                $callable = self::getCallableFromMethodId(
                    $codebase,
                    $callable_id,
                    $container_type_part,
                    new TNamedObject($callable_id->fq_class_name),
                    true,
                );

                if ($callable) {
                    return $callable;
                }
            }

            $function_id = strtolower(ltrim($input_type_part->value, '\\'));

            if ($function_id === '') {
                return null;
            }

            try {
                $function_storage = $codebase->functions->getStorage($statements_analyzer, $function_id);

                if ($codebase->functions->hasSeveralSignatures($function_id, $function_storage)) {
                    return self::getCallableFromCallMap(
                        $codebase,
                        $function_id,
                        $container_type_part,
                        $statements_analyzer,
                    );
                }

                // builtin functions are pure unless listed as impure, whatever their reflected or
                // stubbed storage says: the same rule direct calls follow
                $purity = InternalCallMapHandler::inCallMap($function_id)
                    ? $codebase->functions->getCallMapFunctionCapabilities(
                        $statements_analyzer,
                        $codebase,
                        $function_id,
                        null,
                    )
                    : $function_storage->getWorstCaseCapabilities();

                $callable = new TCallable(
                    $function_storage->params,
                    $function_storage->return_type,
                    $purity,
                    callable_id: $function_id,
                );

                if ($expand_callable) {
                    $expanded_callable = TypeExpander::expandUnion(
                        $codebase,
                        new Union([$callable]),
                        null,
                        null,
                        null,
                        true,
                        true,
                        false,
                        false,
                        true,
                    )->getSingleAtomic();

                    if ($expanded_callable instanceof TCallable) {
                        $callable = $expanded_callable;
                    }
                }

                return self::withoutPurityTemplates($callable, $function_storage->template_types ?? [], $codebase);
            } catch (UnexpectedValueException) {
                if (InternalCallMapHandler::inCallMap($function_id)) {
                    return self::getCallableFromCallMap(
                        $codebase,
                        $function_id,
                        $container_type_part,
                        $statements_analyzer,
                    );
                }
            }
        } elseif ($input_type_part instanceof TKeyedArray) {
            if (($expanded_pairs = self::expandUnionBoundClassStringPair($input_type_part)) !== null) {
                $callables = [];
                foreach ($expanded_pairs as $pair) {
                    $pair_callable = self::getCallableFromAtomic(
                        $codebase,
                        $pair,
                        $container_type_part,
                        $statements_analyzer,
                        $context,
                        $expand_callable,
                    );
                    if ($pair_callable === null) {
                        return null;
                    }
                    $callables[] = $pair_callable;
                }

                $combined_return_type = null;
                $has_null_return = false;
                $params = $callables[0]->params;

                foreach ($callables as $i => $callable) {
                    if ($callable->return_type === null) {
                        $has_null_return = true;
                    } else {
                        $combined_return_type = $combined_return_type === null
                            ? $callable->return_type
                            : Type::combineUnionTypes($combined_return_type, $callable->return_type, $codebase);
                    }

                    if ($i > 0 && $params !== null) {
                        $params = self::combineUnionCallableParams($codebase, $params, $callable->params);
                    }
                }

                return new TCallable(
                    $params,
                    $has_null_return ? null : $combined_return_type,
                );
            }

            $method_id = self::getCallableMethodIdFromTKeyedArray($input_type_part, $codebase);
            if ($method_id instanceof MethodIdentifier) {
                $callable_object = isset($input_type_part->properties[0])
                    && $input_type_part->properties[0]->isSingleAtomic()
                    ? $input_type_part->properties[0]->getSingleAtomic()
                    : null;

                return self::getCallableFromMethodId(
                    $codebase,
                    $method_id,
                    $container_type_part,
                    // a class binds the templates of the generic classes it extends
                    $callable_object instanceof TLiteralString
                        ? new TNamedObject($method_id->fq_class_name)
                        : self::getReceiverOfPair($codebase, $callable_object, $method_id->method_name),
                    $callable_object instanceof TLiteralClassString,
                );
            }
        } elseif ($input_type_part instanceof TNamedObject
            && $input_type_part->value === 'Closure'
        ) {
            return new TClosure();
        } elseif ($input_type_part instanceof TNamedObject
            && ($invokable = self::getInvokeMember($codebase, $input_type_part)) !== null
            && ($codebase->classExists($invokable->value, null, $context)
                || $codebase->classlikes->enumExists($invokable->value))
        ) {
            return self::getCallableFromMethodId(
                $codebase,
                new MethodIdentifier($invokable->value, '__invoke'),
                $container_type_part,
                $invokable,
                false,
                true,
            );
        }

        return null;
    }

    /**
     * A callable value made from a function-like is called without binding its purity templates,
     * which would otherwise leak into the types of its params (`Closure[P](int): int`): they are
     * replaced by their bounds, which is what the callable's own purity assumes.
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     */
    private static function withoutPurityTemplates(
        TCallable $callable,
        array $template_types,
        Codebase $codebase,
    ): TCallable {
        $lower_bounds = [];

        foreach ($template_types as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if (Capabilities::isPurityType($bound)) {
                    $lower_bounds[$template_name][$defining_class] = $bound;
                }
            }
        }

        if ($lower_bounds === []) {
            return $callable;
        }

        return self::replaceTemplates($codebase, $callable, new TemplateResult([], $lower_bounds));
    }

    /**
     * @psalm-mutation-free
     */
    private static function classHasMethod(Codebase $codebase, string $class_name, string $method_name): bool
    {
        return $codebase->classlike_storage_provider->has($class_name)
            && isset(
                $codebase->classlike_storage_provider->get($class_name)->declaring_method_ids[strtolower($method_name)],
            );
    }

    /**
     * `["Class", "method"]` or `[$object_of_a_final_class, "method"]` with a literal method name, where the class has
     * no such method: neither a real one, nor one from `@method`, `@mixin`, `__call` or `__callStatic`
     */
    public static function isLiteralPairOfNoMethod(Codebase $codebase, TKeyedArray $pair): bool
    {
        if (count($pair->properties) !== 2
            || $pair->fallback_params !== null
            || !isset($pair->properties[0], $pair->properties[1])
            || !$pair->properties[1]->isSingleStringLiteral()
            // `parent::method` is resolved by PHP
            || str_contains($pair->properties[1]->getSingleStringLiteral()->value, '::')
        ) {
            return false;
        }

        $class_type = $pair->properties[0];

        if ($class_type->isSingleStringLiteral()) {
            $class_name_lc = strtolower($class_type->getSingleStringLiteral()->value);

            // `self`, `parent` and `static` are not resolved here
            if (in_array($class_name_lc, ['self', 'parent', 'static'], true)) {
                return false;
            }
        } elseif (!$class_type->isSingleAtomic()
            || !($object_type = $class_type->getSingleAtomic()) instanceof TNamedObject
            || $object_type->extra_types
            // the object can be of a subclass that declares the method
            || !$codebase->classExists($object_type->value)
            || ($codebase->classlike_storage_provider->get($object_type->value)->flags & ClassLikeStorage::FINAL) === 0
        ) {
            return false;
        }

        $method_id = self::getCallableMethodIdFromTKeyedArray($pair, $codebase);

        if (!$method_id instanceof MethodIdentifier) {
            return $method_id === 'not-callable';
        }

        if ($codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            $storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

            if ($codebase->methodExists(new MethodIdentifier($method_id->fq_class_name, '__call'))
                || $codebase->methodExists(new MethodIdentifier($method_id->fq_class_name, '__callstatic'))
            ) {
                return false;
            }

            foreach ([
                $storage->name,
                ...$storage->parent_classes,
                ...$storage->used_traits,
                ...$storage->class_implements,
            ] as $declaring_class) {
                if ($codebase->classlike_storage_provider->has($declaring_class)
                    && $codebase->classlike_storage_provider->get($declaring_class)->getMixins() !== []
                ) {
                    return false;
                }
            }
        }

        return self::getCallableFromAtomic($codebase, $pair) === null;
    }

    /**
     * The classes of an intersection, through template bounds and nested intersections
     *
     * @param array<Atomic> $types
     * @return list<string>
     * @psalm-pure
     */
    public static function getIntersectionClassNames(array $types): array
    {
        $class_names = [];

        foreach ($types as $type) {
            if ($type instanceof TTemplateParam) {
                $class_names = [...$class_names, ...self::getIntersectionClassNames($type->as->getAtomicTypes())];
            } elseif ($type instanceof TNamedObject) {
                $class_names[] = $type->value;
            } else {
                continue;
            }

            $class_names = [...$class_names, ...self::getIntersectionClassNames($type->extra_types)];
        }

        return $class_names;
    }

    /**
     * Whether only some objects of the class are callable: an `FFI\CData` is when it holds a function pointer
     *
     * @psalm-pure
     */
    public static function isCallableForSomeValues(TNamedObject $object): bool
    {
        return strtolower($object->value) === 'ffi\cdata';
    }

    /**
     * The member of an object type whose `__invoke` it has: the type itself, or else the first class of those it is
     * intersected with
     */
    public static function getInvokeMember(Codebase $codebase, TNamedObject $object): ?TNamedObject
    {
        if ($codebase->classOrInterfaceOrEnumExists($object->value)
            && $codebase->methodExists(new MethodIdentifier($object->value, '__invoke'))
        ) {
            return $object;
        }

        foreach ($object->getIntersectionTypes() as $member) {
            if ($member instanceof TNamedObject
                && ($codebase->classExists($member->value) || $codebase->classlikes->enumExists($member->value))
                && $codebase->methodExists(new MethodIdentifier($member->value, '__invoke'))
            ) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    private static function isNeitherAnObjectNorAString(Atomic $atomic): bool
    {
        return $atomic instanceof TInt
            || $atomic instanceof TFloat
            || $atomic instanceof TBool
            || $atomic instanceof TNull
            || $atomic instanceof TArray
            || $atomic instanceof TKeyedArray
            || $atomic instanceof TResource
            || $atomic instanceof TClosedResource;
    }

    /**
     * The class named by a template's bound, when the bound is a single object or class-string
     *
     * @psalm-pure
     */
    private static function getTemplateBoundClassName(TTemplateParam $template): ?string
    {
        if (!$template->as->isSingleAtomic()) {
            return null;
        }

        $bound = $template->as->getSingleAtomic();

        if ($bound instanceof TNamedObject) {
            return $bound->value;
        }

        if ($bound instanceof TTemplateParamClass) {
            return self::getSingleTemplateParamClassName($bound);
        }

        if ($bound instanceof TClassString && $bound->as !== 'object') {
            return $bound->as;
        }

        return null;
    }

    /**
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     * @return null|'not-callable'|MethodIdentifier
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function getCallableMethodIdFromTKeyedArray(
        TKeyedArray $input_type_part,
        Codebase $codebase,
        ?string $calling_method_id = null,
        ?string $file_name = null,
    ): string|MethodIdentifier|null {
        if (!isset($input_type_part->properties[0])
            || !isset($input_type_part->properties[1])
            || count($input_type_part->properties) > 2
        ) {
            return 'not-callable';
        }

        [$lhs, $rhs] = $input_type_part->properties;

        // the first item is an object or the name of a class
        if (array_all($lhs->getAtomicTypes(), self::isNeitherAnObjectNorAString(...))) {
            return 'not-callable';
        }

        $rhs_low_info = $rhs->hasMixed() || $rhs->hasScalar();

        if ($rhs_low_info || !$rhs->isSingleStringLiteral()) {
            $method_type = ArrayFetchAnalyzer::replaceTemplatesWithBounds($rhs);

            if (!$method_type->hasMixed() && !$method_type->hasScalar() && !$method_type->hasString()) {
                return 'not-callable';
            }

            if ($calling_method_id || $file_name) {
                foreach ($lhs->getAtomicTypes() as $lhs_atomic_type) {
                    if ($lhs_atomic_type instanceof TNamedObject) {
                        $codebase->analyzer->addMixedMemberName(
                            strtolower($lhs_atomic_type->value) . '::',
                            $calling_method_id ?: $file_name,
                        );
                    } elseif ($lhs_atomic_type instanceof TTemplateParam) {
                        $member_id = self::getTemplateBoundClassName($lhs_atomic_type);

                        if ($member_id) {
                            $codebase->analyzer->addMixedMemberName(
                                strtolower($member_id) . '::',
                                $calling_method_id ?: $file_name,
                            );
                        }
                    }
                }
            }

            return null;
        }

        $method_name = $rhs->getSingleStringLiteral()->value;

        $class_name = null;

        if ($lhs->isSingleStringLiteral()) {
            $class_name = ltrim($lhs->getSingleStringLiteral()->value, '\\');

            // names no class
            if ($class_name === '') {
                return 'not-callable';
            }

            $class_name = $codebase->classlikes->getUnAliasedName($class_name);
        } elseif ($lhs->isSingleAtomic()) {
            $lhs_atomic_type = $lhs->getSingleAtomic();

            if ($lhs_atomic_type instanceof TNamedObject || $lhs_atomic_type instanceof TTemplateParam) {
                // of an intersection, the method is the one of the type that has it
                $class_name = array_find(
                    self::getIntersectionClassNames([$lhs_atomic_type]),
                    static fn(string $name): bool => self::classHasMethod($codebase, $name, $method_name),
                );

                if ($class_name === null) {
                    // a method method_exists() asserts is of an unknown signature
                    foreach ($lhs_atomic_type->extra_types as $extra_type) {
                        if ($extra_type instanceof TObjectWithProperties
                            && isset($extra_type->methods[strtolower($method_name)])
                        ) {
                            return null;
                        }
                    }

                    $class_name = $lhs_atomic_type instanceof TNamedObject
                        ? $lhs_atomic_type->value
                        : self::getTemplateBoundClassName($lhs_atomic_type);
                }
            } elseif ($lhs_atomic_type instanceof TTemplateParamClass) {
                $class_name = self::getSingleTemplateParamClassName($lhs_atomic_type);
            } elseif ($lhs_atomic_type instanceof TClassString && $lhs_atomic_type->as !== 'object') {
                $class_name = $lhs_atomic_type->as;
            }
        }

        if ($class_name !== null && in_array(strtolower($class_name), ['self', 'static', 'parent'], true)) {
            return null;
        }

        if (!$class_name) {
            if ($calling_method_id || $file_name) {
                $codebase->analyzer->addMixedMemberName(
                    strtolower($method_name),
                    $calling_method_id ?: $file_name,
                );
            }

            return null;
        }

        return new MethodIdentifier(
            $class_name,
            strtolower($method_name),
        );
    }

    /**
     * The values of $input_type that $container_type takes only as a callable and that name a non-static method not
     * callable where $context is
     *
     * @param bool $is_property_default the default of a property is taken as set by an instance of its class
     * @return list<Atomic>
     */
    public static function getNonStaticMethodsNotCallableInScope(
        StatementsAnalyzer $statements_analyzer,
        Union $input_type,
        Union $container_type,
        Context $context,
        bool $is_property_default = false,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $non_callable_container_types = [];

        foreach ($container_type->getAtomicTypes() as $container_atomic) {
            if (!$container_atomic instanceof TCallable && !$container_atomic instanceof TCallableString) {
                $non_callable_container_types[] = $container_atomic;
            }
        }

        if (count($non_callable_container_types) === count($container_type->getAtomicTypes())) {
            return [];
        }

        $not_callable = [];

        foreach ($input_type->getAtomicTypes() as $input_atomic) {
            if (self::isNonStaticMethodNotCallableInScope(
                $codebase,
                $input_atomic,
                $context->self,
                $is_property_default
                    || (!$statements_analyzer->isStatic() && isset($context->vars_in_scope['$this'])),
            )
                && ($non_callable_container_types === []
                    || !UnionTypeComparator::isContainedBy(
                        $codebase,
                        new Union([$input_atomic]),
                        new Union($non_callable_container_types),
                    ))
            ) {
                $not_callable[] = $input_atomic;
            }
        }

        return $not_callable;
    }

    /**
     * Expands `[class-string<T>, 'method']` when `T` has a multi-class union bound into one pair per bound class.
     *
     * @return non-empty-list<TKeyedArray>|null
     * @psalm-pure
     */
    public static function expandUnionBoundClassStringPair(TKeyedArray $input_type_part): ?array
    {
        if (!isset($input_type_part->properties[0], $input_type_part->properties[1])
            || count($input_type_part->properties) > 2
            || !$input_type_part->properties[0]->isSingleAtomic()
        ) {
            return null;
        }

        $lhs_atomic = $input_type_part->properties[0]->getSingleAtomic();
        if (!$lhs_atomic instanceof TTemplateParamClass
            || ($bound_objects = $lhs_atomic->getBoundNamedObjects()) === null
            || count($bound_objects) < 2
        ) {
            return null;
        }

        $pairs = [];
        foreach ($bound_objects as $bound_object) {
            $properties = $input_type_part->properties;
            $properties[0] = new Union([new TClassString($bound_object->value, $bound_object)]);
            $pair = $input_type_part->setProperties($properties);
            if ($pair instanceof TKeyedArray) {
                $pairs[] = $pair;
            }
        }

        return $pairs !== [] ? $pairs : null;
    }

    /**
     * @psalm-pure
     */
    private static function getSingleTemplateParamClassName(TTemplateParamClass $class_string): ?string
    {
        $bound_objects = $class_string->getBoundNamedObjects();

        return $bound_objects !== null && count($bound_objects) === 1
            ? $bound_objects[0]->value
            : null;
    }

    /**
     * Combines parameter lists from union-bound callables so trailing optional/variadic parameters
     * and overlapping parameter types do not discard the whole parameter list.
     *
     * @param list<FunctionLikeParameter> $left
     * @param ?list<FunctionLikeParameter> $right
     * @return ?list<FunctionLikeParameter>
     */
    private static function combineUnionCallableParams(
        Codebase $codebase,
        array $left,
        ?array $right,
    ): ?array {
        if ($right === null) {
            return null;
        }

        $left_last = $left !== [] ? $left[array_key_last($left)] : null;
        $right_last = $right !== [] ? $right[array_key_last($right)] : null;
        $left_variadic = $left_last !== null && ($left_last->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? $left_last : null;
        $right_variadic = $right_last !== null && ($right_last->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? $right_last : null;

        $combined = [];
        $max_count = max(count($left), count($right));

        for ($idx = 0; $idx < $max_count; $idx++) {
            $p1 = $left[$idx] ?? $left_variadic;
            $p2 = $right[$idx] ?? $right_variadic;

            if ($p1 !== null && $p2 !== null) {
                if ($p1->type === null) {
                    $type = $p2->type;
                } elseif ($p2->type === null || $p1->type->equals($p2->type)) {
                    $type = $p1->type;
                } else {
                    $type = Type::intersectUnionTypes(
                        $p1->type,
                        $p2->type,
                        $codebase,
                    );

                    if ($type === null) {
                        if ((($p1->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($p1->flags & FunctionLikeParameter::IS_VARIADIC) !== 0)
                            && (($p2->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($p2->flags & FunctionLikeParameter::IS_VARIADIC) !== 0)
                        ) {
                            $type = Type::getNever();
                        } else {
                            return null;
                        }
                    }
                }

                $param = clone $p1;
                $param->type = $type;
                $param->setFlag(FunctionLikeParameter::IS_VARIADIC, ($p1->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 && ($p2->flags & FunctionLikeParameter::IS_VARIADIC) !== 0);
                $param->setFlag(FunctionLikeParameter::IS_OPTIONAL, (($p1->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($p1->flags & FunctionLikeParameter::IS_VARIADIC) !== 0)
                    && (($p2->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($p2->flags & FunctionLikeParameter::IS_VARIADIC) !== 0));
                $param->setFlag(FunctionLikeParameter::BY_REF, ($p1->flags & FunctionLikeParameter::BY_REF) !== 0 || ($p2->flags & FunctionLikeParameter::BY_REF) !== 0);
                $combined[] = $param;
                continue;
            }

            $only = $p1 ?? $p2;
            assert($only !== null);
            $combined[] = $only;
        }

        $trailing_variadic = $left_variadic ?? $right_variadic;
        if ($trailing_variadic !== null
            && ($combined === [] || ($combined[array_key_last($combined)]->flags & FunctionLikeParameter::IS_VARIADIC) === 0)
        ) {
            $combined[] = clone $trailing_variadic;
        }

        return $combined;
    }

    /**
     * Whether $input is a `[Foo::class, 'method']` pair or a `'Foo::method'` string naming a non-static method that
     * isn't callable in the scope of $self_class: PHP calls it on `$this` only from a method of Foo or of a class
     * extending it, and never an abstract one
     */
    private static function isNonStaticMethodNotCallableInScope(
        Codebase $codebase,
        Atomic $input,
        ?string $self_class,
        bool $has_this,
    ): bool {
        if ($input instanceof TKeyedArray
            && ($expanded_pairs = self::expandUnionBoundClassStringPair($input)) !== null
        ) {
            foreach ($expanded_pairs as $pair) {
                if (self::isNonStaticMethodNotCallableInScope($codebase, $pair, $self_class, $has_this)) {
                    return true;
                }
            }

            return false;
        }

        // the class a class-string names may extend the one it is bound to, and implement an abstract method of it
        $class_may_be_extended = false;
        $names_static = false;

        if ($input instanceof TKeyedArray) {
            $class_type = isset($input->properties[0]) && $input->properties[0]->isSingleAtomic()
                ? $input->properties[0]->getSingleAtomic()
                : null;

            // an object calls the method on itself
            if ($class_type instanceof TLiteralString) {
                $method_id = self::getCallableMethodIdFromTKeyedArray($input, $codebase);
            } elseif ($class_type instanceof TClassString
                && $class_type->as_type !== null
                && count($input->properties) === 2
                && isset($input->properties[1])
                && $input->properties[1]->isSingleStringLiteral()
            ) {
                $method_id = new MethodIdentifier(
                    $class_type->as_type->value,
                    strtolower($input->properties[1]->getSingleStringLiteral()->value),
                );
                $class_may_be_extended = true;
                $names_static = $class_type->as_type->is_static;
            } else {
                return false;
            }
        } elseif ($input instanceof TLiteralString) {
            $method_id = CallableStringResolver::getId($codebase, $input->value);
        } else {
            return false;
        }

        if (!$method_id instanceof MethodIdentifier
            || !$codebase->classOrInterfaceOrEnumExists($method_id->fq_class_name)
        ) {
            return false;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            return false;
        }

        $method_storage = $codebase->methods->getStorage($declaring_method_id);

        if (($method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0) {
            return false;
        }

        return (($method_storage->flags & FunctionLikeStorage::ABSTRACT) !== 0 && !$class_may_be_extended)
            || !$has_this
            // `static` of an abstract class is a class extending it, which PHP doesn't call from the abstract one
            || ($names_static
                && $self_class !== null
                && strtolower($self_class) === strtolower($method_id->fq_class_name)
                && ($codebase->classlike_storage_provider->get($self_class)->flags & ClassLikeStorage::ABSTRACT) !== 0)
            || $self_class === null
            || (strtolower($self_class) !== strtolower($method_id->fq_class_name)
                && !$codebase->classExtendsOrImplements($self_class, $method_id->fq_class_name));
    }

    /**
     * The signature of a native function that fits the callable expected best
     *
     * @param non-empty-lowercase-string $function_id
     */
    private static function getCallableFromCallMap(
        Codebase $codebase,
        string $function_id,
        TCallable|TClosure|null $container_type_part,
        ?StatementsAnalyzer $statements_analyzer,
    ): TCallable {
        $args = [];

        $nodes = new NodeDataProvider();

        foreach ($container_type_part->params ?? [] as $i => $param) {
            $arg = new Arg(
                new Variable('_' . $i),
            );

            if ($param->type) {
                $nodes->setType($arg->value, $param->type);
            }

            $args[] = $arg;
        }

        $matching_callable = InternalCallMapHandler::getCallableFromCallMapById(
            $codebase,
            $function_id,
            $args,
            $nodes,
        );

        return new TCallable(
            $matching_callable->params,
            $matching_callable->return_type === null
                ? null
                : FunctionCallReturnTypeFetcher::ignoreFalse(
                    $codebase,
                    $function_id,
                    $matching_callable->return_type,
                ),
            $codebase->functions->getCallMapFunctionCapabilities(
                $statements_analyzer,
                $codebase,
                $function_id,
                null,
            ),
            callable_id: $function_id,
        );
    }
}

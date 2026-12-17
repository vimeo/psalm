<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;

use function explode;
use function preg_match;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * The actions of the classes below a class-like with `@psalm-taint-source-params` (or one registered with
 * Codebase::addTaintSourceParams()): the methods a framework calls with the request, whose parameters are sources in
 * their bodies.
 *
 * @internal
 * @psalm-immutable
 */
final class TaintSourceParams
{
    /**
     * Whether $selector names methods in an `except` list: a method name, or its start followed by `*`
     *
     * @psalm-pure
     */
    public static function isSelector(string $selector): bool
    {
        return preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*\*?$/D', $selector) === 1;
    }

    /**
     * The lowercased selectors of a comma-separated `except` list, or null if it isn't one
     *
     * @return list<lowercase-string>|null
     * @psalm-pure
     */
    public static function parseExcept(string $list): ?array
    {
        $selectors = [];

        foreach (explode(',', $list) as $selector) {
            $selector = trim($selector);

            if (!self::isSelector($selector)) {
                return null;
            }

            $selectors[] = strtolower($selector);
        }

        return $selectors;
    }

    /**
     * The taints the parameters of $method are sources of in its body analysed for $class_storage. A public instance
     * method, or `__invoke()`, gets those of each class-like $class_storage extends or implements that has
     * `@psalm-taint-source-params`, unless that class-like declares or inherits the method with a body, and those
     * Codebase::addTaintAction() gives it. `@psalm-taint-source-params none` on the method leaves out all of them, and
     * an `except` list naming it those of the class-likes.
     *
     * @psalm-capabilities read-props
     */
    private static function ofMethod(Codebase $codebase, ClassLikeStorage $class_storage, MethodStorage $method): int
    {
        $method_name = strtolower((string) $method->cased_name);

        if ($method->is_static
            || $method->no_taint_source_params
            || (str_starts_with($method_name, '__') && $method_name !== '__invoke')
            || ($class_storage->trait_visibility_map[$method_name] ?? $method->visibility)
                !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
        ) {
            return 0;
        }

        $action_taints = $codebase->getTaintActionTaints($class_storage->name, $method_name);
        $taints = 0;

        foreach ([$class_storage->parent_classes, $class_storage->class_implements] as $ancestors) {
            foreach ($ancestors as $ancestor_lc => $_) {
                if (!$codebase->classlike_storage_provider->has($ancestor_lc)) {
                    continue;
                }

                $ancestor = $codebase->classlike_storage_provider->get($ancestor_lc);
                [$registered_taints, $registered_except] = $codebase->getRegisteredTaintSourceParams($ancestor_lc);

                if ($ancestor->taint_source_params === 0 && $registered_taints === 0) {
                    continue;
                }

                if (self::excepts($ancestor->taint_source_params_except, $method_name)
                    || self::excepts($registered_except, $method_name)
                ) {
                    return $action_taints;
                }

                if (!self::declaresConcreteMethod($codebase, $ancestor, $method_name)) {
                    $taints |= $ancestor->taint_source_params | $registered_taints;
                }
            }
        }

        return $taints | $action_taints;
    }

    /**
     * The parameters of $method, whose body is analysed for $class_storage, with the taints they are sources of in it
     * as those of an action (see ofMethod()) added to those of their own `@psalm-taint-source`. A parameter whose
     * native type takes objects, which a framework resolves from its container or loads for a route, or that
     * `@psalm-taint-source-params none` names, gets none.
     *
     * @param list<FunctionLikeParameter> $params
     * @return list<FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    public static function addToParams(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodStorage $method,
        array $params,
    ): array {
        $action_taints = self::ofMethod($codebase, $class_storage, $method);

        if ($action_taints === 0) {
            return $params;
        }

        foreach ($params as $offset => $param) {
            if ($param->no_taint_source_params
                || $param->signature_type?->hasObjectType() === true
                || ($param->taint_source_types | $action_taints) === $param->taint_source_types
            ) {
                continue;
            }

            // the storage of the parameter is shared by the classes the body is analysed for
            $param = clone $param;
            $param->taint_source_types |= $action_taints;
            $params[$offset] = $param;
        }

        return $params;
    }

    /**
     * @param list<lowercase-string> $selectors
     * @psalm-pure
     */
    private static function excepts(array $selectors, string $method_name): bool
    {
        foreach ($selectors as $selector) {
            if (str_ends_with($selector, '*')
                ? str_starts_with($method_name, substr($selector, 0, -1))
                : $method_name === $selector
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $ancestor declares or inherits a method $method_name with a body: that method, or an override of it, is
     * the framework's, but an implementation of an abstract or interface method is an action
     *
     * @psalm-capabilities read-props
     */
    private static function declaresConcreteMethod(
        Codebase $codebase,
        ClassLikeStorage $ancestor,
        string $method_name,
    ): bool {
        $declaring_method_id = $ancestor->declaring_method_ids[$method_name] ?? null;

        if ($declaring_method_id === null) {
            return false;
        }

        $declaring_class = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);

        return !$declaring_class->is_interface
            && !($declaring_class->methods[$declaring_method_id->method_name]->abstract ?? true);
    }
}

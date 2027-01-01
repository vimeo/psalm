<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\MethodStorage;
use WeakMap;

use function array_pop;
use function array_values;
use function explode;
use function str_starts_with;
use function strtolower;

/**
 * The storage of a method holds what the methods it calls on `$this` or `static` write, as its own class has them. The
 * class it is called on may override these.
 *
 * @internal
 */
final class CalledOverridesResolver
{
    /** @var ?WeakMap<MethodStorage, array<lowercase-string, array<lowercase-string, MethodStorage>>> */
    private static ?WeakMap $overrides = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$overrides = null;
    }

    /**
     * The methods of $class_name that run instead of those a method calls, itself or through the methods it calls, when
     * it is called on $class_name
     *
     * @return array<lowercase-string, MethodStorage> by method name
     */
    public static function getOverrides(Codebase $codebase, MethodStorage $method_storage, string $class_name): array
    {
        if ((!$method_storage->called_function_like_ids && !$method_storage->param_calls)
            || !$codebase->classlike_storage_provider->has($class_name)
        ) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);

        if (!$class_storage->parent_classes && !$class_storage->used_traits) {
            return [];
        }

        if (self::$overrides === null) {
            /** @var WeakMap<MethodStorage, array<lowercase-string, array<lowercase-string, MethodStorage>>> */
            self::$overrides = new WeakMap();
        }

        $class_name_lc = strtolower($class_storage->name);
        $memoized = self::$overrides[$method_storage] ?? [];

        if (!isset($memoized[$class_name_lc])) {
            $memoized[$class_name_lc] = self::findOverrides($codebase, $method_storage, $class_storage->name);
            self::$overrides[$method_storage] = $memoized;
        }

        return $memoized[$class_name_lc];
    }

    /**
     * @return array<lowercase-string, MethodStorage>
     * @psalm-capabilities read-props
     */
    private static function findOverrides(Codebase $codebase, MethodStorage $method_storage, string $class_name): array
    {
        $overrides = [];
        /** @var WeakMap<MethodStorage, true> */
        $seen = new WeakMap();
        $seen[$method_storage] = true;
        $queue = [$method_storage];

        while ($queue) {
            $caller_storage = array_pop($queue);

            foreach (self::getCallsOnThis($caller_storage) as $call_id => $_) {
                $run_storage = self::getRunStorage($codebase, $caller_storage, $call_id, $class_name);

                if ($run_storage === null) {
                    continue;
                }

                [$called_class, $method_name] = explode('::', $call_id, 2) + [1 => ''];

                if ($run_storage !== self::getMethodStorage($codebase, $called_class, $method_name)) {
                    $overrides[$method_name] = $run_storage;
                }

                if (!isset($seen[$run_storage])) {
                    $seen[$run_storage] = true;
                    $queue[] = $run_storage;
                }
            }
        }

        return $overrides;
    }

    /**
     * The method that a call of the body of $caller_storage runs on $class_name, which the caller is called on. Null if
     * the call is not one of a method of its class or of a parent class.
     *
     * @param lowercase-string $call_id one of FunctionLikeStorage::$called_function_like_ids
     * @psalm-capabilities read-props
     */
    public static function getRunStorage(
        Codebase $codebase,
        MethodStorage $caller_storage,
        string $call_id,
        string $class_name,
    ): ?MethodStorage {
        [$called_class, $method_name] = explode('::', $call_id, 2) + [1 => ''];
        $caller_class = strtolower($caller_storage->defining_fqcln ?? '');

        if ($method_name === ''
            || !$codebase->classlike_storage_provider->has($called_class)
            || !$codebase->classlike_storage_provider->has($caller_class)
        ) {
            return null;
        }

        $caller_class_storage = $codebase->classlike_storage_provider->get($caller_class);

        if ($called_class !== $caller_class) {
            // `parent::method()` runs the method it names
            return isset($caller_class_storage->parent_classes[$called_class])
                ? self::getMethodStorage($codebase, $called_class, $method_name)
                : null;
        }

        $is_virtual = isset($caller_storage->virtual_calls[$method_name]);

        if ($caller_class_storage->is_trait) {
            return self::getMethodStorage(
                $codebase,
                $is_virtual ? $class_name : self::getClassUsingTrait($codebase, $caller_class, $class_name),
                $method_name,
            );
        }

        $called_storage = self::getMethodStorage($codebase, $called_class, $method_name);

        return $is_virtual && $called_storage?->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ? self::getMethodStorage($codebase, $class_name, $method_name)
            : $called_storage;
    }

    /**
     * What `self` is in a trait, for a method of it called on $class_name
     *
     * @psalm-capabilities read-props
     */
    private static function getClassUsingTrait(Codebase $codebase, string $trait_name, string $class_name): string
    {
        $parent_classes = $codebase->classlike_storage_provider->get($class_name)->parent_classes;

        foreach ([$class_name, ...array_values($parent_classes)] as $using_class) {
            if (self::usesTrait($codebase, $using_class, $trait_name)) {
                return $using_class;
            }
        }

        return $class_name;
    }

    /**
     * Whether the class or trait uses the trait, itself or through another trait
     *
     * @psalm-capabilities read-props
     */
    private static function usesTrait(Codebase $codebase, string $class_name, string $trait_name): bool
    {
        $seen = [];
        $queue = [$class_name];

        while ($queue) {
            $user_name = strtolower(array_pop($queue));

            if (isset($seen[$user_name]) || !$codebase->classlike_storage_provider->has($user_name)) {
                continue;
            }

            $seen[$user_name] = true;
            $used_traits = $codebase->classlike_storage_provider->get($user_name)->used_traits;

            if (isset($used_traits[$trait_name])) {
                return true;
            }

            $queue = [...$queue, ...array_values($used_traits)];
        }

        return false;
    }

    /**
     * The calls of the body, and those of the closures it passes to a call
     *
     * @return array<lowercase-string, true>
     * @psalm-mutation-free
     */
    private static function getCallsOnThis(MethodStorage $method_storage): array
    {
        $calls = $method_storage->called_function_like_ids;

        foreach ($method_storage->param_calls as [$param_name, $callee_id, $arg]) {
            if ($param_name === 'this' && $arg === null && !str_starts_with($callee_id, '$')) {
                $calls[$callee_id] = true;
            }
        }

        return $calls;
    }

    /**
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function getMethodStorage(
        Codebase $codebase,
        string $class_name,
        string $method_name,
    ): ?MethodStorage {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($class_name, $method_name),
        );

        return $declaring_method_id === null ? null : $codebase->methods->getStorage($declaring_method_id);
    }
}

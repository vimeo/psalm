<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\MethodStorage;
use WeakMap;

use function array_pop;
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
            $caller_class = strtolower($caller_storage->defining_fqcln ?? '');

            foreach (self::getCallsOnThis($caller_storage) as $call_id => $_) {
                [$called_class, $method_name] = explode('::', $call_id, 2) + [1 => ''];

                if ($method_name === '' || !$codebase->classlike_storage_provider->has($called_class)) {
                    continue;
                }

                $callee_storage = self::getMethodStorage($codebase, $called_class, $method_name);

                if ($called_class === $caller_class) {
                    // the class using a trait may replace its private methods too
                    $is_private = $callee_storage?->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                        && !$codebase->classlike_storage_provider->get($called_class)->is_trait;

                    $run_storage = $is_private
                        ? $callee_storage
                        : self::getMethodStorage($codebase, $class_name, $method_name);

                    if ($run_storage !== null && $run_storage !== $callee_storage) {
                        $overrides[$method_name] = $run_storage;
                    }
                } elseif ($codebase->classlike_storage_provider->has($caller_class)
                    && isset($codebase->classlike_storage_provider->get($caller_class)->parent_classes[$called_class])
                ) {
                    // `parent::method()` runs the method it names
                    $run_storage = $callee_storage;
                } else {
                    continue;
                }

                if ($run_storage !== null && !isset($seen[$run_storage])) {
                    $seen[$run_storage] = true;
                    $queue[] = $run_storage;
                }
            }
        }

        return $overrides;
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

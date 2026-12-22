<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Closure;
use Psalm\Codebase;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Storage\FunctionLikeStorage;

use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_values;
use function function_exists;
use function is_a;
use function is_array;
use function str_contains;

use const ARRAY_FILTER_USE_KEY;

/**
 * The scanner records an unqualified call in a namespace as a call of `namespace\name` too, the function a file could
 * declare there (see FunctionLikeStorage::$called_function_like_ids and $param_calls). If nothing declares it, whoever
 * follows the calls of a body finds no function-like for it: no file can tell whether the body has the call.
 *
 * @internal
 */
final class CalledFunctions
{
    /**
     * The namespaced functions a run knows after its analysis, when it has scanned every stub too
     *
     * @return list<string>
     */
    public static function getDeclared(Codebase $codebase): array
    {
        $functions = $codebase->functions->getAllStubbedFunctions();
        foreach (FileStorageProvider::getAll() as $file_storage) {
            $functions += $file_storage->functions + $file_storage->declaring_function_ids;
        }

        return array_values(array_filter(
            array_keys($functions),
            static fn(string $function_id): bool => str_contains($function_id, '\\'),
        ));
    }

    /**
     * @param array<string, array{mixed, mixed}> $signatures see Pass::applyOverlays()
     * @param list<string> $declared see getDeclared()
     * @return array<string, array{mixed, mixed}> without the calls of namespaced functions that nothing declares
     */
    public static function withoutUndeclared(array $signatures, array $declared): array
    {
        $declared = array_fill_keys($declared, true);
        $may_exist = static fn(string $callee_id): bool => !str_contains($callee_id, '\\')
            // a method, of a class or of what a parameter or a property holds
            || str_contains($callee_id, '::')
            || isset($declared[$callee_id])
            // Psalm reflects the functions of its process
            || function_exists($callee_id);

        /** @var array<string, array{mixed, mixed}> */
        return self::filterCalls($signatures, $may_exist);
    }

    /**
     * @param array<array-key, mixed> $node of a tree of storages, see StorageFingerprint
     * @param Closure(string): bool $may_exist
     * @return array<array-key, mixed>
     */
    private static function filterCalls(array $node, Closure $may_exist): array
    {
        $is_function_like = is_a($node['#'] ?? null, FunctionLikeStorage::class, true);

        foreach (array_keys($node) as $key) {
            if (!is_array($node[$key])) {
                continue;
            }

            if ($is_function_like && $key === 'called_function_like_ids') {
                /** @var array<string, true> $calls */
                $calls = $node[$key];
                $node[$key] = array_filter($calls, $may_exist, ARRAY_FILTER_USE_KEY);
            } elseif ($is_function_like && $key === 'param_calls') {
                /** @var list<array{string, string, ...}> $calls */
                $calls = $node[$key];
                $node[$key] = array_values(array_filter(
                    $calls,
                    static fn(array $call): bool => $may_exist($call[1]),
                ));
            } else {
                $node[$key] = self::filterCalls($node[$key], $may_exist);
            }
        }

        return $node;
    }
}

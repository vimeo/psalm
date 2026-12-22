<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Codebase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\Possibilities;

use function strtolower;

/**
 * @internal
 */
final class AssertionsFromInheritanceResolver
{
    /**
     * The assertions of a method, those that hold when it returns true and those that hold when it returns false, with
     * the ones inherited from the methods it overrides: those of parent classes first
     *
     * @return array{array<int, Possibilities>, array<int, Possibilities>, array<int, Possibilities>}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function resolve(
        Codebase $codebase,
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): array {
        $assertions = $method_storage->assertions;
        $if_true_assertions = $method_storage->if_true_assertions;
        $if_false_assertions = $method_storage->if_false_assertions;

        $method_name_lc = strtolower($method_storage->cased_name ?? '');

        foreach ($called_class->overridden_method_ids[$method_name_lc] ?? [] as $ancestor_method_id) {
            $ancestor_storage = $codebase->classlike_storage_provider->get($ancestor_method_id->fq_class_name);
            // it may be a `@method`
            $ancestor_method_storage = $ancestor_storage->methods[$ancestor_method_id->method_name] ?? null;

            if ($ancestor_method_storage !== null) {
                $assertions += $ancestor_method_storage->assertions;
                $if_true_assertions += $ancestor_method_storage->if_true_assertions;
                $if_false_assertions += $ancestor_method_storage->if_false_assertions;
            }
        }

        return [$assertions, $if_true_assertions, $if_false_assertions];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function hasAny(
        Codebase $codebase,
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): bool {
        return self::resolve($codebase, $method_storage, $called_class) !== [[], [], []];
    }
}

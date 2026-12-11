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
 * @psalm-capabilities read-props|write-this-props|write-props|write-refs
 */
final class AssertionsFromInheritanceResolver
{
    /**
     * Ancestor methods, by called class and method name
     *
     * @var array<string, list<MethodStorage>>
     */
    private array $ancestor_methods = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * @return array<int,Possibilities>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function resolve(
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): array {
        return $this->resolveKind($method_storage, $called_class, 'assertions');
    }

    /**
     * @return array<int,Possibilities>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function resolveIfTrue(
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): array {
        return $this->resolveKind($method_storage, $called_class, 'if_true_assertions');
    }

    /**
     * @return array<int,Possibilities>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function resolveIfFalse(
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): array {
        return $this->resolveKind($method_storage, $called_class, 'if_false_assertions');
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function hasAny(
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
    ): bool {
        return $this->resolve($method_storage, $called_class)
            || $this->resolveIfTrue($method_storage, $called_class)
            || $this->resolveIfFalse($method_storage, $called_class);
    }

    /**
     * @param 'assertions'|'if_true_assertions'|'if_false_assertions' $kind
     * @return array<int,Possibilities>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function resolveKind(
        MethodStorage $method_storage,
        ClassLikeStorage $called_class,
        string $kind,
    ): array {
        $method_name_lc = strtolower($method_storage->cased_name ?? '');

        $pick = static fn(MethodStorage $storage): array => match ($kind) {
            'assertions' => $storage->assertions,
            'if_true_assertions' => $storage->if_true_assertions,
            'if_false_assertions' => $storage->if_false_assertions,
        };

        $assertions = $pick($method_storage);

        /**
         * Since the inheritance does not provide its own assertions, we have to detect those
         * from inherited classes
         */
        foreach ($this->getAncestorMethods($called_class, $method_name_lc) as $ancestor_method_storage) {
            $assertions += $pick($ancestor_method_storage);
        }

        return $assertions;
    }

    /**
     * The method of each parent class and interface that declares it, in that order
     *
     * @return list<MethodStorage>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function getAncestorMethods(ClassLikeStorage $called_class, string $method_name_lc): array
    {
        $key = $called_class->name . '::' . $method_name_lc;

        if (isset($this->ancestor_methods[$key])) {
            return $this->ancestor_methods[$key];
        }

        $ancestor_methods = [];

        foreach ([...$called_class->parent_classes, ...$called_class->class_implements] as $ancestor) {
            if (!$this->codebase->classOrInterfaceOrEnumExists($ancestor)) {
                continue;
            }

            $ancestor_storage = $this->codebase->classlike_storage_provider->get(
                $this->codebase->classlikes->getUnAliasedName($ancestor),
            );

            if (isset($ancestor_storage->methods[$method_name_lc])) {
                $ancestor_methods[] = $ancestor_storage->methods[$method_name_lc];
            }
        }

        return $this->ancestor_methods[$key] = $ancestor_methods;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Codebase;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Union;

use function array_key_first;
use function str_contains;

/**
 * The lower bounds of the type templates (`@template T super Cat`) of the codebase, keyed by
 * `TTemplateParam::$defining_class` (`fn-…` for a function-like) and the template name. The storages hold the lower
 * bounds as declared, by the declaration that wins (a stub over the code it overrides). This index holds them expanded
 * in the scope of their declaration, and is rebuilt each time the codebase is populated. A type expanded for a class
 * holds its own: `TTemplateParam::$super`.
 *
 * @internal
 */
final class TypeTemplateLowerBounds
{
    /**
     * @var array<string, array<string, Union>>
     */
    private array $bounds = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * Rebuilds the index from the storages, after each population as what the lower bounds name may have changed.
     * `static` stays for the called class, and `self` and `parent` of a trait for the class using it
     * ({@see self::resolveFor()}).
     */
    public function rebuild(): void
    {
        $this->bounds = [];

        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            $this->add($storage, $storage);

            foreach ($storage->methods as $method_storage) {
                $this->add($method_storage, $storage);
            }
        }

        foreach (FileStorageProvider::getAll() as $file_storage) {
            foreach ($file_storage->functions as $function_storage) {
                $this->add($function_storage, null);
            }
        }
    }

    private function add(ClassLikeStorage|FunctionLikeStorage $storage, ?ClassLikeStorage $class_storage): void
    {
        foreach ($storage->type_template_lower_bounds as $template_name => $lower_bound) {
            $defining_id = array_key_first($storage->template_types[$template_name] ?? []);

            if ($defining_id !== null) {
                $this->bounds[$defining_id][$template_name] = TypeExpander::expandUnion(
                    $this->codebase,
                    $lower_bound,
                    $class_storage?->is_trait ? null : $class_storage?->name,
                    null,
                    $class_storage?->parent_class,
                );
            }
        }
    }

    /**
     * The lower bound of the template, if it has one
     *
     * @psalm-mutation-free
     */
    public function get(string $defining_id, string $template_name): ?Union
    {
        ReadRecorder::templateLowerBound($defining_id, $template_name);

        return $this->bounds[$defining_id][$template_name] ?? null;
    }

    /**
     * The lower bound of a class template as a class with these bindings sees it: `static` in it is that class
     */
    public function getForClass(string $defining_class, string $template_name, ClassLikeStorage $class_storage): ?Union
    {
        $lower_bound = $this->get($defining_class, $template_name);

        return $lower_bound === null ? null : TypeExpander::expandUnion(
            $this->codebase,
            $lower_bound,
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
            true,
            false,
            $class_storage->final,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmpty(): bool
    {
        ReadRecorder::templateLowerBound('', '');

        return $this->bounds === [];
    }

    /**
     * The lower bound as a call of a method sees it: `static` is the called class, and `self` and `parent` of a trait
     * are those of the class using it
     */
    public static function resolveFor(Codebase $codebase, Union $lower_bound, ?string $method_id): Union
    {
        if ($method_id === null || !str_contains($method_id, '::')) {
            return $lower_bound;
        }

        $method_id = MethodIdentifier::wrap($method_id);
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id) ?? $method_id;

        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)
            || !$codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
        ) {
            return $lower_bound;
        }

        $self_storage = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name);

        return TypeExpander::expandUnion(
            $codebase,
            $lower_bound,
            $self_storage->name,
            $codebase->classlike_storage_provider->get($method_id->fq_class_name)->name,
            $self_storage->parent_class,
        );
    }
}

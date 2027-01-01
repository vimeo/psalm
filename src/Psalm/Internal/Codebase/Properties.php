<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\PropertyExistenceProvider;
use Psalm\Internal\Provider\PropertyTypeProvider;
use Psalm\Internal\Provider\PropertyVisibilityProvider;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Union;
use UnexpectedValueException;

use function explode;
use function ltrim;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 *
 * Handles information about class properties
 */
final class Properties
{
    public PropertyExistenceProvider $property_existence_provider;

    public PropertyTypeProvider $property_type_provider;

    public PropertyVisibilityProvider $property_visibility_provider;


    public function __construct(
        private readonly ClassLikeStorageProvider $classlike_storage_provider,
        private readonly ClassLikes $classlikes,
    ) {
        $this->property_existence_provider = new PropertyExistenceProvider();
        $this->property_visibility_provider = new PropertyVisibilityProvider();
        $this->property_type_provider = new PropertyTypeProvider();
    }

    /**
     * @param string $property_id `Class::$name`
     * @return array{string, string} the class and the name
     * @psalm-pure
     */
    public static function splitPropertyId(string $property_id): array
    {
        $divider = (int) strpos($property_id, '::$');

        return [substr($property_id, 0, $divider), substr($property_id, $divider + 3)];
    }

    /**
     * Whether or not a given property exists
     */
    public function propertyExists(
        Codebase $codebase,
        string $property_id,
        bool $read_mode,
        ?StatementsSource $source = null,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): bool {
        // remove leading backslash if it exists
        $property_id = ltrim($property_id, '\\');

        [$fq_class_name, $property_name] = explode('::$', $property_id);
        $fq_class_name_lc = strtolower($fq_class_name);

        if ($this->property_existence_provider->has($fq_class_name)) {
            $property_exists = $this->property_existence_provider->doesPropertyExist(
                $fq_class_name,
                $property_name,
                $read_mode,
                $source,
                $context,
                $code_location,
            );

            if ($property_exists !== null) {
                return $property_exists;
            }
        }

        $class_storage = $this->classlikes->getStorageFor($fq_class_name);

        if (!$class_storage) {
            return false;
        }

        if ($source
            && $context
            && $context->self !== $fq_class_name
            && !$context->collect_initializations
        ) {
            $codebase->addReferenceToClass($fq_class_name_lc, $code_location, $context, $source->getFilePath());
        }

        if (isset($class_storage->declaring_property_ids[$property_name])) {
            $declaring_property_class = strtolower($class_storage->declaring_property_ids[$property_name]);

            $codebase->addReferenceToProperty(
                $declaring_property_class,
                $property_name,
                $read_mode,
                $code_location,
                $context,
                $source?->getFilePath(),
            );

            return true;
        }

        $codebase->addReferenceToMissingProperty(
            $fq_class_name_lc,
            $property_name,
            $code_location,
            $context,
            $source?->getFilePath(),
        );
        return false;
    }

    /**
     * Whether a plugin says that the class or interface has the property, which nothing has to declare then
     */
    public function isKnownToPlugin(
        string $property_id,
        bool $read_mode,
        ?StatementsSource $source,
        ?Context $context,
        ?CodeLocation $code_location = null,
    ): bool {
        [$fq_class_name, $property_name] = self::splitPropertyId($property_id);

        return $this->property_existence_provider->has($fq_class_name)
            && $this->property_existence_provider->doesPropertyExist(
                $fq_class_name,
                $property_name,
                $read_mode,
                $source,
                $context,
                $code_location,
            ) === true;
    }

    public function getDeclaringClassForProperty(
        string $property_id,
        bool $read_mode,
        ?StatementsSource $source = null,
    ): ?string {
        [$fq_class_name, $property_name] = explode('::$', $property_id);

        if ($this->property_existence_provider->has($fq_class_name)) {
            if ($this->property_existence_provider->doesPropertyExist(
                $fq_class_name,
                $property_name,
                $read_mode,
                $source,
                null,
            )) {
                return $fq_class_name;
            }
        }

        $class_storage = $this->classlikes->getStorageFor($fq_class_name);

        if ($class_storage && isset($class_storage->declaring_property_ids[$property_name])) {
            return $class_storage->declaring_property_ids[$property_name];
        }

        return null;
    }

    /**
     * Get the class this property appears in (vs is declared in, which could give a trait)
     */
    public function getAppearingClassForProperty(string $property_id): ?string
    {
        [$fq_class_name, $property_name] = explode('::$', $property_id);

        if ($this->property_existence_provider->has($fq_class_name)) {
            if ($this->property_existence_provider->doesPropertyExist(
                $fq_class_name,
                $property_name,
                true,
                null,
                null,
            )) {
                return $fq_class_name;
            }
        }

        $class_storage = $this->classlikes->getStorageFor($fq_class_name);

        if ($class_storage && isset($class_storage->appearing_property_ids[$property_name])) {
            $appearing_property_id = $class_storage->appearing_property_ids[$property_name];

            return explode('::$', $appearing_property_id)[0];
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function getStorage(string $property_id): PropertyStorage
    {
        return $this->findStorage($property_id)
            ?? throw new UnexpectedValueException('Property ' . $property_id . ' should exist');
    }

    /**
     * The storage of the property where it is declared, if the class declares or inherits it. The class must exist.
     *
     * @psalm-mutation-free
     */
    public function findStorage(string $property_id): ?PropertyStorage
    {
        // remove leading backslash if it exists
        $property_id = ltrim($property_id, '\\');

        [$fq_class_name, $property_name] = explode('::$', $property_id);

        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        if (!isset($class_storage->declaring_property_ids[$property_name])) {
            return null;
        }

        return $this->classlike_storage_provider->get($class_storage->declaring_property_ids[$property_name])
            ->properties[$property_name] ?? null;
    }

    /**
     * The class `self` is in the type of the property: of one declared in a trait, the class using the trait
     */
    public function getSelfStorage(ClassLikeStorage $declaring_class_storage, string $property_id): ClassLikeStorage
    {
        if (!$declaring_class_storage->is_trait) {
            return $declaring_class_storage;
        }

        return $this->classlikes->getStorageFor(
            $this->getAppearingClassForProperty($property_id) ?? explode('::$', $property_id)[0],
        ) ?? $declaring_class_storage;
    }

    public function getPropertyType(
        string $property_id,
        bool $property_set,
        ?StatementsSource $source = null,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): ?Union {
        // remove leading backslash if it exists
        $property_id = ltrim($property_id, '\\');

        [$fq_class_name, $property_name] = explode('::$', $property_id);

        if ($this->property_type_provider->has($fq_class_name)) {
            $property_type = $this->property_type_provider->getPropertyType(
                $fq_class_name,
                $property_name,
                !$property_set,
                $source,
                $context,
            );

            if ($property_type !== null) {
                return $property_type;
            }
        }

        $class_storage = $this->classlikes->getStorageFor($fq_class_name);

        if ($class_storage && isset($class_storage->declaring_property_ids[$property_name])) {
            $declaring_property_class = $class_storage->declaring_property_ids[$property_name];
            $declaring_class_storage = $this->classlike_storage_provider->get($declaring_property_class);

            if (isset($declaring_class_storage->properties[$property_name])) {
                $storage = $declaring_class_storage->properties[$property_name];
            } else {
                throw new UnexpectedValueException('Property ' . $property_id . ' should exist');
            }
        } elseif ($this->isKnownToPlugin($property_id, !$property_set, $source, $context, $code_location)) {
            // the plugin gave no type for it above
            return null;
        } else {
            throw new UnexpectedValueException('Property ' . $property_id . ' should exist');
        }

        if ($storage->type) {
            $pseudo_property_type = $this->getPseudoTypeOfProperty($class_storage, $property_name, $property_set);

            if ($pseudo_property_type !== null) {
                return $pseudo_property_type;
            }

            if ($property_set) {
                $setter_param_type = $storage->hook_set?->param_type;
                // a write from outside the hooks goes through the set hook, one inside them sets the backing value
                if ($setter_param_type !== null
                    && ($declaring_class_storage->is_interface
                        || !self::isInHookOf($source, $declaring_class_storage->name, $property_name))
                ) {
                    return $setter_param_type;
                }
            }

            return $storage->type;
        }

        if (!isset($class_storage->overridden_property_ids[$property_name])) {
            return null;
        }

        foreach ($class_storage->overridden_property_ids[$property_name] as $overridden_property_id) {
            $overridden_storage = $this->getStorage($overridden_property_id);

            if ($overridden_storage->type) {
                return $overridden_storage->type;
            }
        }

        return null;
    }

    /**
     * The `@property` type that replaces the type of a property of the class, where the property is accessible.
     *
     * A `@property` of the class where the property appears, or of one of its ancestors or used traits, describes the
     * magic property that `__get()` or `__set()` serves where the property is inaccessible, or the magic property of
     * the ancestor or trait. It doesn't replace the type of the property where the property is accessible. A
     * `@property` of a subclass of that class narrows the type of the property.
     *
     * @psalm-capabilities read-props
     */
    public function getPseudoTypeOfProperty(
        ClassLikeStorage $class_storage,
        string $property_name,
        bool $property_set,
    ): ?Union {
        $key = '$' . $property_name;
        $pseudo_property_type = self::getPseudoPropertyTypes($class_storage, $property_set)[$key] ?? null;
        $appearing_property_id = $class_storage->appearing_property_ids[$property_name] ?? null;

        // without `__get()` or `__set()`, a `@property` can only narrow the type of the property
        if ($pseudo_property_type === null
            || $appearing_property_id === null
            || (!isset($class_storage->declaring_method_ids['__get'])
                && !isset($class_storage->declaring_method_ids['__set']))
        ) {
            return $pseudo_property_type;
        }

        [$appearing_class] = explode('::$', $appearing_property_id);
        $appearing_class_storage = $this->classlike_storage_provider->get($appearing_class);

        if (!isset(self::getPseudoPropertyTypes($appearing_class_storage, $property_set)[$key])) {
            return $pseudo_property_type;
        }

        $declaring_class_storage = $this->classlike_storage_provider->get(
            $class_storage->declaring_property_ids[$property_name] ?? $appearing_class,
        );
        $property_storage = $declaring_class_storage->properties[$property_name] ?? null;

        if ($property_storage === null || $property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
            return null;
        }

        // a public property is never served by `__get()` or `__set()`: a `@property` of the class where it appears,
        // of a subclass, or of the trait that declares it narrows it
        for ($storage = $class_storage;;) {
            if (isset(self::getDeclaredPseudoPropertyNames($storage, $property_set)[$key])) {
                return $pseudo_property_type;
            }

            if (strtolower($storage->name) === strtolower($appearing_class) || $storage->parent_class === null) {
                break;
            }

            $storage = $this->classlike_storage_provider->get($storage->parent_class);
        }

        return $declaring_class_storage->is_trait
            && isset(self::getDeclaredPseudoPropertyNames($declaring_class_storage, $property_set)[$key])
                ? $pseudo_property_type
                : null;
    }

    /**
     * @return array<string, Union>
     * @psalm-capabilities read-props
     */
    private static function getPseudoPropertyTypes(ClassLikeStorage $storage, bool $property_set): array
    {
        return $property_set ? $storage->pseudo_property_set_types : $storage->pseudo_property_get_types;
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getDeclaredPseudoPropertyNames(ClassLikeStorage $storage, bool $property_set): array
    {
        return $property_set
            ? $storage->declared_pseudo_property_set_names
            : $storage->declared_pseudo_property_get_names;
    }

    /**
     * Whether the code is in a hook of the property
     */
    public static function isInHookOf(?StatementsSource $source, string $class_name, string $property_name): bool
    {
        while ($source !== null) {
            if ($source instanceof ClosureAnalyzer
                && ($hook_id = $source->getPropertyHookId()) !== null
            ) {
                // the hook of a trait's property is analysed for the class using the trait
                $hook_class = explode('::$', $hook_id, 2)[0];
                $hook_property_id = $hook_class . '::$' . $property_name;
                $declaring_class = $source->getCodebase()->properties->getDeclaringClassForProperty(
                    $hook_property_id,
                    true,
                );

                return $declaring_class !== null
                    && strtolower($declaring_class) === strtolower($class_name)
                    // property names are case-sensitive
                    && str_starts_with(substr($hook_id, strlen($hook_class)), '::$' . $property_name . '::');
            }

            // a hook contains only closures, not other functions or classes
            if ($source instanceof ClassLikeAnalyzer
                || $source instanceof FileAnalyzer
                || ($source instanceof FunctionLikeAnalyzer && !$source instanceof ClosureAnalyzer)
            ) {
                return false;
            }

            $parent_source = $source->getSource();

            if ($parent_source === $source) {
                return false;
            }

            $source = $parent_source;
        }

        return false;
    }
}

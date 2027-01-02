<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\VarLikeIdentifier;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\Properties;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Issue\DeprecatedProperty;
use Psalm\Issue\InternalClass;
use Psalm\Issue\InternalProperty;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\Issue\UndefinedMagicPropertyAssignment;
use Psalm\Issue\UndefinedMagicPropertyFetch;
use Psalm\Issue\UndefinedPropertyAssignment;
use Psalm\Issue\UndefinedPropertyFetch;
use Psalm\Issue\UndefinedThisPropertyAssignment;
use Psalm\Issue\UndefinedThisPropertyFetch;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNamedObject;

use function array_any;
use function array_map;
use function count;
use function explode;
use function preg_match;
use function strtolower;

/**
 * What reading and writing a property have in common: finding the part of the object that has it, resolving it through
 * `__get()`/`__set()`, and checking the property once it is found or reporting that it isn't
 *
 * @internal
 */
final class PropertyAccessAnalyzer
{
    /**
     * The first of the types that is a class declaring the property, preferably not as one $self can't access or as
     * one of an interface it implements
     *
     * @param array<Atomic> $types
     */
    public static function findClassWithProperty(
        Codebase $codebase,
        array $types,
        string $prop_name,
        ?string $self,
        bool $is_write = false,
    ): ?TNamedObject {
        $fallback = null;

        foreach ($types as $type) {
            if (!$type instanceof TNamedObject
                || !$codebase->classExists($type->value)
                || !isset($codebase->classlike_storage_provider->get($type->value)->declaring_property_ids[$prop_name])
            ) {
                continue;
            }

            if (!self::isInaccessibleFrom($codebase, $type->value, $prop_name, $self, $is_write)
                && !self::isInheritedFromInterface($codebase, $type->value, $prop_name)
            ) {
                return $type;
            }

            $fallback ??= $type;
        }

        return $fallback;
    }

    /**
     * Whether an abstract class has the property only from an interface it implements
     *
     * @psalm-capabilities read-props
     */
    public static function isInheritedFromInterface(
        Codebase $codebase,
        string $fq_class_name,
        string $prop_name,
    ): bool {
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $declaring_class = $class_storage->declaring_property_ids[$prop_name] ?? null;

        return $class_storage->abstract
            && $declaring_class !== null
            && $codebase->classlike_storage_provider->get($declaring_class)->is_interface;
    }

    /**
     * The interface declaring the hook for the access, of those of an abstract class that leaves the property to its
     * children
     */
    public static function findInterfaceWithInheritedHook(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
        bool $is_write,
    ): ?string {
        if (!self::isInheritedFromInterface($codebase, $class_storage->name, $prop_name)) {
            return null;
        }

        $interface = self::findInterfaceWithPropertyHook(
            $codebase,
            array_map(
                static fn(string $interface): TNamedObject => new TNamedObject($interface),
                $class_storage->class_implements,
            ),
            $prop_name,
            $is_write,
        );

        return $interface !== null
            ? $codebase->classlike_storage_provider->get($interface->value)->declaring_property_ids[$prop_name]
            : null;
    }

    /**
     * The part of an intersection that declares the property: a class, or else an interface with a hook for the
     * access, unless a part is a final class, which would have to declare the property. The hook wins over a property
     * $self can't access, which a child of the class implementing the interface makes public, and over the property of
     * an interface the class implements.
     *
     * @param array<Atomic> $parts
     */
    public static function findPartDeclaringProperty(
        Codebase $codebase,
        array $parts,
        string $prop_name,
        ?string $self,
        bool $is_write,
    ): ?TNamedObject {
        $declaring_class = self::findClassWithProperty($codebase, $parts, $prop_name, $self, $is_write);

        if ($declaring_class !== null
            && !self::isInaccessibleFrom($codebase, $declaring_class->value, $prop_name, $self, $is_write)
            && !self::isInheritedFromInterface($codebase, $declaring_class->value, $prop_name)
        ) {
            return $declaring_class;
        }

        foreach ($parts as $part) {
            if ($part instanceof TNamedObject
                && $codebase->classExists($part->value)
                && $codebase->classlike_storage_provider->get($part->value)->final
            ) {
                return $declaring_class;
            }
        }

        return self::findInterfaceWithPropertyHook($codebase, $parts, $prop_name, $is_write) ?? $declaring_class;
    }

    /**
     * Whether the code of $self can't read, or write, the property the class declares, as
     * ClassLikeAnalyzer::checkPropertyVisibility() decides without a visibility provider
     *
     * @psalm-capabilities read-props
     */
    public static function isInaccessibleFrom(
        Codebase $codebase,
        string $fq_class_name,
        string $prop_name,
        ?string $self,
        bool $is_write,
    ): bool {
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $declaring_class = $class_storage->declaring_property_ids[$prop_name] ?? null;
        $appearing_property_id = $class_storage->appearing_property_ids[$prop_name] ?? null;
        $appearing_class = $appearing_property_id !== null ? explode('::$', $appearing_property_id)[0] : null;
        $property = $declaring_class !== null
            ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$prop_name] ?? null
            : null;

        if ($property === null || $appearing_class === null || $appearing_class === $self) {
            return false;
        }

        $visibility = $is_write ? $property->set_visibility : $property->visibility;

        return $visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            || ($visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED
                && ($self === null
                    || !ClassLikeAnalyzer::isProtectedPropertyVisible(
                        $codebase,
                        $appearing_class,
                        $prop_name,
                        $self,
                    )));
    }

    /**
     * Since PHP 8.4 interfaces can declare hooked properties
     *
     * @param array<Atomic> $parts
     */
    private static function findInterfaceWithPropertyHook(
        Codebase $codebase,
        array $parts,
        string $prop_name,
        bool $is_write,
    ): ?TNamedObject {
        if ($codebase->analysis_php_version_id < 8_04_00) {
            return null;
        }

        foreach ($parts as $part) {
            if (!$part instanceof TNamedObject || !$codebase->interfaceExists($part->value)) {
                continue;
            }

            $declaring_interface = $codebase->classlike_storage_provider->get($part->value)
                ->declaring_property_ids[$prop_name] ?? null;

            if ($declaring_interface === null) {
                continue;
            }

            $property = $codebase->classlike_storage_provider->get($declaring_interface)->properties[$prop_name];

            if (($is_write ? $property->hook_set : $property->hook_get) !== null) {
                return $part;
            }
        }

        return null;
    }

    /**
     * The mixin of the class that has the property, real or `@property`. A `@property` is accessed through the
     * `__get()` or `__set()` of the class, or of the mixin for an interface. The first mixin with the property is the
     * one accessed, also for a write it doesn't allow.
     *
     * @return array{type: TNamedObject, storage: ClassLikeStorage, ...}|null
     */
    public static function findMixinWithProperty(
        Codebase $codebase,
        TNamedObject $type,
        string $prop_name,
        bool $is_write,
        bool $in_assignment = false,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): ?array {
        $class_storage = $codebase->classlike_storage_provider->get($type->value);
        $magic_method = $is_write ? '__set' : '__get';

        // one that can't be read says nothing of what the `__get()` of the class returns
        $skips_unreadable = !$is_write
            && !$class_storage->is_interface
            && isset($class_storage->declaring_method_ids['__get']);

        return MixinLookup::findMember(
            $codebase,
            $class_storage,
            $type,
            static fn(ClassLikeStorage $mixin_storage): bool => ($codebase->propertyExists(
                $mixin_storage->name . '::$' . $prop_name,
                !$is_write && !$in_assignment,
                $statements_analyzer,
                $context,
                $code_location,
            ) && !($skips_unreadable && self::isUnreadable($codebase, $mixin_storage->name . '::$' . $prop_name)))
                || ((isset($mixin_storage->pseudo_property_get_types['$' . $prop_name])
                    || ($is_write && isset($mixin_storage->pseudo_property_set_types['$' . $prop_name])))
                && isset(($class_storage->is_interface ? $mixin_storage : $class_storage)
                    ->declaring_method_ids[$magic_method])),
        );
    }

    /**
     * Whether the property can't be read as one of the object from outside its class
     *
     * @psalm-capabilities read-props
     */
    private static function isUnreadable(Codebase $codebase, string $property_id): bool
    {
        $property = $codebase->properties->findStorage($property_id);

        return $property !== null
            && ($property->is_static
                || $property->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
                || self::isWriteOnly($property));
    }

    /**
     * Whether the property is a virtual one with a set hook only
     *
     * @psalm-mutation-free
     */
    public static function isWriteOnly(PropertyStorage $property): bool
    {
        return $property->is_virtual
            && $property->hook_set !== null
            && $property->hook_get === null
            && !$property->is_abstract;
    }

    /**
     * Whether the access calls the `__get()` or `__set()` $magic_method_id: the property is missing or inaccessible
     * and isn't the private one of the class the code is in, which is accessed directly, whatever the child has for
     * a magic method
     */
    public static function callsMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        bool $property_exists,
        ?string $lhs_var_id,
        MethodIdentifier $magic_method_id,
        bool $is_write,
    ): bool {
        return ($property_exists
                ? self::isInaccessibleFromOutside(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $fq_class_name . '::$' . $prop_name,
                    $fq_class_name,
                    $lhs_var_id,
                    $is_write,
                )
                : !self::isPropertyOfSelfOnChild(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $fq_class_name,
                    $prop_name,
                    $is_write,
                ))
            && self::magicMethodExists($statements_analyzer, $stmt, $context, $magic_method_id);
    }

    /**
     * Whether the property isn't visible from here for the access, outside the class and `$this`
     */
    public static function isInaccessibleFromOutside(
        StatementsAnalyzer $statements_analyzer,
        Expr $stmt,
        Context $context,
        string $property_id,
        string $fq_class_name,
        ?string $lhs_var_id,
        bool $is_write,
    ): bool {
        return $lhs_var_id !== '$this'
            && $fq_class_name !== $context->self
            && ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                false,
                $is_write,
            ) !== true;
    }

    /**
     * Whether the property is one of the current class that is reached on an object of a child class, where a private
     * property of the current class is still the one accessed
     */
    public static function isPropertyOfSelfOnChild(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        bool $is_write,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        return $context->self !== null
            && $fq_class_name !== $context->self
            && $codebase->classlikes->classExtends($fq_class_name, $context->self)
            && $codebase->propertyExists(
                $context->self . '::$' . $prop_name,
                !$is_write,
                $statements_analyzer,
                $context,
                !$is_write && $codebase->collect_locations
                    ? new CodeLocation($statements_analyzer, $stmt)
                    : null,
            );
    }

    /**
     * Whether the class has the `__get()` or `__set()` that an access to a missing or inaccessible property calls
     */
    private static function magicMethodExists(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        MethodIdentifier $magic_method_id,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        return $codebase->methodExists(
            $magic_method_id,
            $context->calling_method_id,
            $codebase->collect_locations
                ? new CodeLocation($statements_analyzer, $stmt)
                : null,
            !$context->collect_initializations
                ? $statements_analyzer
                : null,
            $statements_analyzer->getFilePath(),
        );
    }

    /**
     * Queues the rename of an instance property (Psalter `--move`), which `parent::$name::get()` names in a hook
     */
    public static function handleRename(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|StaticPropertyFetch $stmt,
        string $declaring_property_class,
        string $prop_name,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$codebase->properties_to_rename) {
            return;
        }

        $new_property_name = $codebase->properties_to_rename[strtolower($declaring_property_class) . '::$' . $prop_name]
            ?? null;

        if ($new_property_name !== null) {
            $name_end = (int) $stmt->name->getAttribute('endFilePos');

            // `$object->{'name'}` ends after its name, which is an expression
            if ((int) $stmt->getAttribute('endFilePos') > $name_end) {
                $new_property_name = '\'' . $new_property_name . '\'';
            } elseif ($stmt->name instanceof VarLikeIdentifier) {
                $new_property_name = '$' . $new_property_name;
            }

            FileManipulationBuffer::add(
                $statements_analyzer->getFilePath(),
                [
                    new FileManipulation(
                        (int) $stmt->name->getAttribute('startFilePos'),
                        $name_end + 1,
                        $new_property_name,
                    ),
                ],
            );
        }
    }

    /**
     * Checks a declared property that is read or written: internal, or newer than the analysed PHP version
     *
     * @param string $reported_property_id the property as the issues name it
     */
    public static function checkDeclaredProperty(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|StaticPropertyFetch $stmt,
        Context $context,
        string $prop_name,
        string $reported_property_id,
        ClassLikeStorage $declaring_class_storage,
        bool $is_write,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $property_storage = $declaring_class_storage->properties[$prop_name] ?? null;

        if ($property_storage === null) {
            return;
        }

        // A property inherits the availability of its (native) declaring class unless it
        // carries a later `@since` of its own, which then takes priority. Reported when the
        // owning value came from e.g. a native factory return, so the class is never named in
        // the analysed code and would otherwise go unchecked.
        $property_since_id = $property_storage->since_php_version_id
            ?? $declaring_class_storage->since_php_version_id;

        if (!$declaring_class_storage->user_defined
            && $property_since_id !== null
            && ($codebase->getGuardedPhpVersionId($context) ?? $codebase->analysis_php_version_id)
                < $property_since_id
            && !$codebase->isClassLikePolyfilled($declaring_class_storage->name)
        ) {
            $message = $reported_property_id . ' ' . $codebase->getUnavailableSymbolMessageSuffix($property_since_id);
            $code_location = new CodeLocation($statements_analyzer, $stmt);

            IssueBuffer::maybeAdd(
                $is_write
                    ? new UndefinedPropertyAssignment($message, $code_location, $reported_property_id)
                    : new UndefinedPropertyFetch($message, $code_location, $reported_property_id),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $caller_identifier = $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName() ?? '';

        // a class reaching the properties it declares, also from a trait, can't break their restriction
        if (strtolower($declaring_class_storage->name) !== strtolower($context->self ?? '')
            && !NamespaceAnalyzer::isWithinAny($caller_identifier, $property_storage->internal)
        ) {
            IssueBuffer::maybeAdd(
                new InternalProperty(
                    $reported_property_id
                        . ' is internal to ' . InternalClass::listToPhrase($property_storage->internal)
                        . ' but called from ' . ($caller_identifier ?: 'root namespace'),
                    new CodeLocation($statements_analyzer, $stmt),
                    $reported_property_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Reports a deprecated property by its declaring class, whichever class it is reached through
     */
    public static function checkDeprecation(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|StaticPropertyFetch $stmt,
        string $prop_name,
        ClassLikeStorage $declaring_class_storage,
    ): void {
        $declaring_property_id = $declaring_class_storage->name . '::$' . $prop_name;

        if (isset($declaring_class_storage->properties[$prop_name])
            && $declaring_class_storage->properties[$prop_name]->deprecated
        ) {
            $message = $declaring_property_id . ' is marked deprecated';
        } elseif (!$declaring_class_storage->user_defined) {
            $message = PhpDeprecations::getPropertyMessage($declaring_property_id, $declaring_property_id);
        } else {
            $message = null;
        }

        // a hook is part of the property, so it can use the property it declares
        if ($message !== null
            && !Properties::isInHookOf($statements_analyzer, $declaring_class_storage->name, $prop_name)
        ) {
            IssueBuffer::maybeAdd(
                new DeprecatedProperty(
                    $message,
                    new CodeLocation($statements_analyzer, $stmt),
                    $declaring_property_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param bool $is_static_property whether the property is static, as it is reached
     */
    public static function reportUndefinedProperty(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|StaticPropertyFetch $stmt,
        string $property_id,
        bool $is_write,
        bool $on_this = false,
        bool $through_magic_method = false,
        bool $is_static_property = false,
    ): void {
        if (!$is_static_property && self::allowsUndeclaredProperty($statements_analyzer->codebase, $property_id)) {
            return;
        }

        $kind = $is_static_property ? 'Static' : ($through_magic_method && !$on_this ? 'Magic instance' : 'Instance');
        $message = $kind . ' property ' . $property_id . ' is not defined';

        if (!$is_static_property && !$through_magic_method) {
            $message .= self::getPseudoPropertyHint($statements_analyzer->codebase, $property_id, $is_write);
        }

        $code_location = new CodeLocation($statements_analyzer, $stmt);

        if ($on_this) {
            $issue = $is_write
                ? new UndefinedThisPropertyAssignment($message, $code_location, $property_id)
                : new UndefinedThisPropertyFetch($message, $code_location, $property_id);
        } elseif ($through_magic_method) {
            $issue = $is_write
                ? new UndefinedMagicPropertyAssignment($message, $code_location, $property_id)
                : new UndefinedMagicPropertyFetch($message, $code_location, $property_id);
        } else {
            $issue = $is_write
                ? new UndefinedPropertyAssignment($message, $code_location, $property_id)
                : new UndefinedPropertyFetch($message, $code_location, $property_id);
        }

        IssueBuffer::maybeAdd($issue, $statements_analyzer->getSuppressedIssues());

        if ($on_this && !$through_magic_method && !$is_static_property) {
            self::declareUndefinedProperty($statements_analyzer, $issue::getIssueType(), $property_id);
        }
    }

    /**
     * Whether `#[AllowDynamicProperties]` lets the objects of the class have the property, which the class doesn't
     * declare. `@psalm-seal-properties` or a `@property` tag still limits them to the properties of the docblock.
     *
     * @psalm-capabilities read-props
     */
    public static function allowsUndeclaredProperty(Codebase $codebase, string $property_id): bool
    {
        $parts = explode('::$', $property_id, 2);

        if (count($parts) !== 2 || !$codebase->classlike_storage_provider->has($parts[0])) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($parts[0]);

        // a static property reached through an object is declared
        return $class_storage->sealed_properties !== true
            && !isset($class_storage->declaring_property_ids[$parts[1]])
            && $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase);
    }

    /**
     * Psalter's fix of an undefined property of $this: a declaration of it, untyped (MissingPropertyType adds the
     * type), in the class the code using it is in
     */
    private static function declareUndefinedProperty(
        StatementsAnalyzer $statements_analyzer,
        string $issue_type,
        string $property_id,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$codebase->shouldFixIssueType(
            $issue_type,
            $statements_analyzer->getFilePath(),
            $statements_analyzer->getSuppressedIssues(),
        )) {
            return;
        }

        // the code of a trait is analysed in the trait's file, not in the class using it: it gets no fix
        $source = $statements_analyzer->getClassLikeAnalyzer();

        if (!$source instanceof ClassAnalyzer) {
            return;
        }

        $parts = explode('::$', $property_id, 2);

        if (count($parts) !== 2) {
            return;
        }

        [$fq_class_name, $property_name] = $parts;
        $fq_class_name_lc = strtolower($fq_class_name);

        if (!$codebase->classlike_storage_provider->has($fq_class_name_lc)
            || $fq_class_name_lc !== strtolower($source->getFQCLN())
            || !preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $property_name)
        ) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name_lc);

        // a readonly class can only have typed properties, a static property can't share its name with another one,
        // a property of its docblock is read through __get(), and a declared property is no longer read or written
        // through __get() or __set()
        if ($class_storage->readonly
            || isset($class_storage->declaring_property_ids[$property_name])
            || isset($class_storage->pseudo_property_get_types['$' . $property_name])
            || isset($class_storage->pseudo_property_set_types['$' . $property_name])
            || isset($class_storage->declaring_method_ids['__get'])
            || isset($class_storage->declaring_method_ids['__set'])
        ) {
            return;
        }

        $declaration = $source->getPropertyDeclaration($property_name);
        $file_path = $source->getFilePath();

        if ($declaration === null
            || isset(FileManipulationBuffer::getManipulationsForFile($file_path)[$declaration->getKey()])
        ) {
            return;
        }

        // a subclass declaring the property itself or through a trait, with a type or another visibility, couldn't
        // extend the class anymore, and one with __get() or __set() would no longer have them called for it
        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            if (isset($storage->parent_classes[$fq_class_name_lc])
                && (isset($storage->declaring_property_ids[$property_name])
                    || isset($storage->declaring_method_ids['__get'])
                    || isset($storage->declaring_method_ids['__set']))
            ) {
                return;
            }
        }

        FileManipulationBuffer::add($file_path, [$declaration]);
    }

    /**
     * Whether a property that a docblock of the class declares exists without `__get()` or `__set()`: where the config
     * or `#[AllowDynamicProperties]` lets the docblock stand for it, or in an ArrayObject or an ArrayIterator, which
     * read and write it as an item (ARRAY_AS_PROPS)
     *
     * @psalm-capabilities read-props
     */
    public static function hasPseudoPropertiesWithoutMagicMethod(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
    ): bool {
        return $codebase->config->use_phpdoc_property_without_magic_or_parent
            || isset($class_storage->parent_classes['arrayobject'])
            || isset($class_storage->parent_classes['arrayiterator'])
            || $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase);
    }

    /**
     * A property a docblock of its class declares is only read through `__get()` (written through `__set()`) unless
     * the config says otherwise: the message of an undefined one says so
     *
     * @psalm-capabilities read-props
     */
    private static function getPseudoPropertyHint(Codebase $codebase, string $property_id, bool $is_write): string
    {
        $parts = explode('::$', $property_id, 2);

        if (count($parts) !== 2 || !$codebase->classlike_storage_provider->has($parts[0])) {
            return '';
        }

        $class_storage = $codebase->classlike_storage_provider->get($parts[0]);
        $pseudo_property_types = $is_write
            ? $class_storage->pseudo_property_set_types
            : $class_storage->pseudo_property_get_types;

        if (!isset($pseudo_property_types['$' . $parts[1]])) {
            return '';
        }

        return ', but a docblock of ' . $class_storage->name . ' declares it: add '
            . ($is_write ? '__set()' : '__get()') . ' to ' . $class_storage->name
            . ', or set usePhpDocPropertiesWithoutMagicCall="true" in the config';
    }

    public static function reportUndefinedClass(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        TNamedObject $lhs_type_part,
        bool $is_write,
    ): bool {
        $message = 'Cannot ' . ($is_write ? 'set' : 'get') . ' properties of undefined '
            . ($lhs_type_part->from_docblock ? 'docblock ' : '') . 'class ' . $lhs_type_part->value;
        $code_location = new CodeLocation($statements_analyzer, $stmt);

        return IssueBuffer::acceptsOrRecords(
            $lhs_type_part->from_docblock
                ? new UndefinedDocblockClass($message, $code_location, $lhs_type_part->value)
                : new UndefinedClass($message, $code_location, $lhs_type_part->value),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether the object is also of a class `class_exists()` found, which may have any property
     *
     * @param array<Atomic> $intersection_types
     * @psalm-pure
     */
    public static function intersectsWithPhantomClass(Context $context, array $intersection_types): bool
    {
        return array_any(
            $intersection_types,
            static fn(Atomic $intersection_type): bool => $intersection_type instanceof TNamedObject
                && $context->isPhantomClass($intersection_type->value),
        );
    }
}

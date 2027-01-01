<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\DeprecatedClass;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_keys;
use function array_reverse;
use function array_values;
use function count;
use function in_array;

/**
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ClassLikeStorage implements HasAttributesInterface
{
    use CustomMetadataTrait;
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const POPULATED = 1 << 0;

    public const STUBBED = 1 << 1;

    public const DEPRECATED = 1 << 2;

    /**
     * Whether $sealed_properties comes from the class-like's own `@seal-properties` or `@psalm-seal-properties`
     *
     * @internal
     */
    public const EXPLICITLY_SEALED_PROPERTIES = 1 << 3;

    /**
     * Whether $sealed_methods comes from the class-like's own `@seal-methods` or `@psalm-seal-methods`
     *
     * @internal
     */
    public const EXPLICITLY_SEALED_METHODS = 1 << 4;

    public const OVERRIDE_PROPERTY_VISIBILITY = 1 << 5;

    public const OVERRIDE_METHOD_VISIBILITY = 1 << 6;

    /**
     * Is this class user-defined
     */
    public const USER_DEFINED = 1 << 7;

    public const ABSTRACT = 1 << 8;

    public const FINAL = 1 << 9;

    /**
     * An anonymous class cannot be extended
     */
    public const ANONYMOUS = 1 << 10;

    public const FINAL_FROM_DOCBLOCK = 1 << 11;

    /**
     * Whether this process analysed a class using the trait. Only kept for plugins: Psalm reads what all the processes
     * found, in Analyzer::$used_traits.
     */
    public const TRAIT_USED = 1 << 12;

    public const IS_TRAIT = 1 << 13;

    public const IS_INTERFACE = 1 << 14;

    public const IS_ENUM = 1 << 15;

    public const HAS_MUTATIONS_ANNOTATION = 1 << 16;

    /**
     * Whether the class is a marker interface without a class-level purity annotation: it declares no method or
     * property, nor inherits one, so it does nothing and counts as pure. Its contract caps no implementer, as it has
     * none of their methods to cap.
     */
    public const IS_MARKER_INTERFACE = 1 << 17;

    public const SPECIALIZE_INSTANCE = 1 << 18;

    /**
     * Whether the class, or a class it extends, has `@psalm-taint-specialize`: its instances are
     * specialized, so they may not change once constructed and its methods may not change other
     * objects or global state (see {@see Capabilities::TAINT_SPECIALIZED})
     */
    public const TAINT_SPECIALIZE = 1 << 19;

    /**
     * Whether the class is only specialized because a class it extends has `@psalm-taint-specialize`
     */
    public const INHERITS_TAINT_SPECIALIZE = 1 << 20;

    /**
     * Whether the methods of the class only run from the command line (`@psalm-cli-only`): what they print goes to a
     * terminal, not to an HTML response
     */
    public const CLI_ONLY = 1 << 21;

    /**
     * Whether the instances of the class only exist in command-line processes (`@psalm-cli-only-instances`): its
     * instance methods, and the function-likes requiring an instance of it, only run from the command line
     */
    public const CLI_ONLY_INSTANCES = 1 << 22;

    /**
     * Whether only command-line processes load the class-like, which a plugin can say of e.g. the classes of a test
     * suite, in AfterCodebasePopulatedInterface: its code only runs from the command line, whatever it overrides. It
     * also holds for the class-likes extending or implementing it, but not for the classes using it as a trait. Unlike
     * $cli_only, it doesn't make Psalm report the code calling it.
     */
    public const CLI_ONLY_LOADED = 1 << 23;

    public const HAS_CHILDREN = 1 << 24;

    public const HAS_VISITOR_ISSUES = 1 << 25;

    public const PRESERVE_CONSTRUCTOR_SIGNATURE = 1 << 26;

    public const ENFORCE_TEMPLATE_INHERITANCE = 1 << 27;

    public const PUBLIC_API = 1 << 28;

    public const READONLY = 1 << 29;

    /** The constants above that hold */
    public int $flags = 0;

    public ?ClassLikeMagicMembers $magic = null;

    public ?ClassLikeDetails $details = null;

    /**
     * @var array<string, ClassConstantStorage>
     */
    public array $constants = [];

    /**
     * Aliases to help Psalm understand constant refs
     */
    public ?Aliases $aliases = null;

    /**
     * @var list<non-empty-string>
     */
    public array $internal = [];

    /**
     * Interfaces this class implements directly
     *
     * @var array<lowercase-string, string>
     */
    public array $direct_class_interfaces = [];

    /**
     * Interfaces this class implements explicitly and implicitly
     *
     * @var array<lowercase-string, string>
     */
    public array $class_implements = [];

    /**
     * Parent interfaces
     *
     * @var  array<lowercase-string, string>
     */
    public array $parent_interfaces = [];

    /**
     * There can only be one direct parent class
     */
    public ?string $parent_class = null;

    /**
     * Parent classes
     *
     * @var array<lowercase-string, string>
     */
    public array $parent_classes = [];

    public ?CodeLocation $location = null;

    public ?CodeLocation $stmt_location = null;

    public ?CodeLocation $namespace_name_location = null;

    /**
     * @var array<lowercase-string, string>
     */
    public array $used_traits = [];

    /** @var CapabilitySet */
    public int $capabilities = Capabilities::ALL;

    /**
     * @var array<lowercase-string, MethodStorage>
     */
    public array $methods = [];

    /**
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $declaring_method_ids = [];

    /**
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $appearing_method_ids = [];

    /**
     * Map from lowercase method name to list of declarations in order from parent, to grandparent, to
     * great-grandparent, etc **including traits and interfaces**. Ancestors that don't have their own declaration are
     * skipped.
     *
     * @var array<lowercase-string, array<string, MethodIdentifier>>
     */
    public array $overridden_method_ids = [];

    /**
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $documenting_method_ids = [];

    /**
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $inheritable_method_ids = [];

    /**
     * Per method name, the class-like it was inherited from, as `class` or, when a trait alias renames it,
     * `class::method`.
     *
     * @internal
     * @var array<lowercase-string, lowercase-string>
     */
    public array $inherited_method_sources = [];

    /**
     * @var array<string, PropertyStorage>
     */
    public array $properties = [];

    /**
     * @var array<string, string>
     */
    public array $declaring_property_ids = [];

    /**
     * @var array<string, string>
     */
    public array $appearing_property_ids = [];

    /**
     * @var array<string, string>
     */
    public array $inheritable_property_ids = [];

    /**
     * @var array<string, array<string>>
     */
    public array $overridden_property_ids = [];

    /**
     * An array holding the class template "as" types.
     *
     * It's the de-facto list of all templates on a given class.
     *
     * The name of the template is the first key. The nested array is keyed by the defining class
     * (i.e. the same as the class name). This allows operations with the same-named template defined
     * across multiple classes to not run into trouble.
     *
     * @var array<string, non-empty-array<string, Union>>|null
     */
    public ?array $template_types = null;

    /**
     * A map of which generic classlikes are extended or implemented by this class or interface.
     *
     * The annotation "@extends Traversable<SomeClass, SomeOtherClass>" would generate an entry of
     *
     * [
     *     "Traversable" => [
     *         "TKey" => new Union([new TNamedObject("SomeClass")]),
     *         "TValue" => new Union([new TNamedObject("SomeOtherClass")])
     *     ]
     * ]
     *
     * @var array<string, array<string, Union>>|null
     */
    public ?array $template_extended_params = null;


    /**
     * @var array<string, bool>
     */
    public array $initialized_properties = [];

    /**
     * The classes that extend or implement it directly, or all its descendants once populated for a codebase that
     * may run the taint analysis (Codebase::mayRunTaintAnalysis())
     *
     * @var array<lowercase-string, bool>
     */
    public array $dependent_classlikes = [];

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    public ?string $description = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(public string $name)
    {
    }

    /**
     * @psalm-mutation-free
     */
    public function isPure(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::NONE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function isMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function isExternalMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::EXTERNAL_MUTATION_FREE, $this->capabilities);
    }

    /**
     * @return list<AttributeStorage>
     */
    #[Override]
    public function getAttributeStorages(): array
    {
        return $this->attributes;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasAttributeIncludingParents(
        string $fq_class_name,
        Codebase $codebase,
    ): bool {
        if ($this->hasAttribute($fq_class_name)) {
            return true;
        }

        foreach ($this->parent_classes as $parent_class) {
            // skip missing dependencies
            if (!$codebase->classlike_storage_provider->has($parent_class)) {
                continue;
            }
            $parent_class_storage = $codebase->classlike_storage_provider->get($parent_class);
            if ($parent_class_storage->hasAttribute($fq_class_name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many template params a use of this class must give: all but the trailing ones with a default.
     *
     * @psalm-mutation-free
     */
    public function getRequiredTemplateParamCount(): int
    {
        $required_param_count = count($this->template_types ?? []);

        foreach (array_reverse(array_keys($this->template_types ?? [])) as $template_name) {
            if (!isset($this->details?->template_defaults[$template_name])) {
                break;
            }

            $required_param_count--;
        }

        return $required_param_count;
    }

    /**
     * Get the template constraint types for the class.
     *
     * @return list<Union>
     * @psalm-mutation-free
     */
    public function getClassTemplateTypes(): array
    {
        $type_params = [];

        foreach ($this->template_types ?? [] as $type_map) {
            $type_params[] = array_values($type_map)[0];
        }

        return $type_params;
    }

    /**
     * How the type arguments of the template at $offset compare.
     *
     * @psalm-mutation-free
     */
    public function getTemplateVariance(int $offset): TemplateVariance
    {
        if (isset($this->details?->template_contravariants[$offset])) {
            return TemplateVariance::Contravariant;
        }

        if ($this->details?->template_covariants[$offset] ?? false) {
            return TemplateVariance::Covariant;
        }

        return TemplateVariance::Invariant;
    }

    /**
     * @deprecated Will be removed in psalm-plugin-api 0.5.0; read namedMixins, which now holds only the named mixins
     *     the class declares (and those plugins added).
     * @return list<TNamedObject>
     * @psalm-mutation-free
     */
    public function getNamedMixinsForLookup(): array
    {
        return $this->magic?->namedMixins ?? [];
    }

    /**
     * @deprecated Will be removed in psalm-plugin-api 0.5.0. The class whose templates the type arguments of the
     *     mixin are written with: the class declaring them, or the class itself.
     * @psalm-mutation-free
     */
    public function getNamedMixinDeclaringClass(TNamedObject $mixin): string
    {
        foreach ($mixin instanceof TGenericObject ? $mixin->type_params : [] as $type_param) {
            foreach ($type_param->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TTemplateParam) {
                    return $atomic_type->defining_class;
                }
            }
        }

        return $this->name;
    }

    /**
     * @deprecated Will be removed in psalm-plugin-api 0.5.0; read namedMixins and templatedMixins.
     * @return list<TNamedObject|TTemplateParam>
     * @psalm-mutation-free
     */
    public function getOwnMixins(): array
    {
        return $this->getMixins();
    }

    /**
     * The mixins the class declares in declaration order, then those plugins added to namedMixins or
     * templatedMixins. Those of its traits and parent classes are not included.
     *
     * @internal
     * @return list<TNamedObject|TTemplateParam>
     * @psalm-mutation-free
     */
    public function getMixins(): array
    {
        if (($this->magic?->namedMixins ?? []) === [] && ($this->magic?->templatedMixins ?? []) === []) {
            return [];
        }

        $current_mixins = [...($this->magic?->namedMixins ?? []), ...($this->magic?->templatedMixins ?? [])];
        $mixins = [];

        foreach ($this->magic?->declaredMixins ?? [] as $mixin) {
            if (in_array($mixin, $current_mixins, true)) {
                $mixins[] = $mixin;
            }
        }

        foreach ($current_mixins as $mixin) {
            if (!in_array($mixin, $this->magic?->declaredMixins ?? [], true)) {
                $mixins[] = $mixin;
            }
        }

        return $mixins;
    }

    /**
     * @internal
     * @return 'interface'|'trait'|'enum'|'class'
     * @psalm-mutation-free
     */
    public function getKind(): string
    {
        return match (true) {
            $this->hasFlag(self::IS_INTERFACE) => 'interface',
            $this->hasFlag(self::IS_TRAIT) => 'trait',
            $this->hasFlag(self::IS_ENUM) => 'enum',
            default => 'class',
        };
    }

    /**
     * @psalm-mutation-free
     */
    public function hasSealedProperties(Config $config): bool
    {
        return $this->magic?->sealed_properties ?? ($this->hasFlag(self::USER_DEFINED) ? $config->seal_all_properties : false);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasSealedMethods(Config $config): bool
    {
        return $this->magic?->sealed_methods ?? ($this->hasFlag(self::USER_DEFINED) ? $config->seal_all_methods : false);
    }

    /**
     * @psalm-mutation-free
     */
    private function hasAttribute(string $fq_class_name): bool
    {
        return array_any(
            $this->attributes,
            static fn(AttributeStorage $attribute): bool => $fq_class_name === $attribute->fq_class_name,
        );
    }

    /**
     * @return array<int, string>
     * @psalm-mutation-free
     */
    public function getSuppressedIssuesForTemplateExtendParams(): array
    {
        $allowed_issue_types = [
            DeprecatedClass::getIssueType(),
        ];
        $suppressed_issues_for_template_extend_params = [];
        foreach ($this->details?->suppressed_issues ?? [] as $offset => $suppressed_issue) {
            if (!in_array($suppressed_issue, $allowed_issue_types, true)) {
                continue;
            }
            $suppressed_issues_for_template_extend_params[$offset] = $suppressed_issue;
        }
        return $suppressed_issues_for_template_extend_params;
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-mutation-free
     */
    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-external-mutation-free
     */
    public function setFlag(int $flag, bool $value): void
    {
        $this->flags = $value ? $this->flags | $flag : $this->flags & ~$flag;
    }

    /**
     * $magic, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownMagic(): ClassLikeMagicMembers
    {
        return $this->magic ??= new ClassLikeMagicMembers();
    }

    /**
     * Writes a property of $magic, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setMagic(string $name, mixed $value): void
    {
        if ($this->magic === null) {
            static $defaults = null;
            $defaults ??= new ClassLikeMagicMembers();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownMagic()->{$name} = $value;
    }

    /**
     * $details, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownDetails(): ClassLikeDetails
    {
        return $this->details ??= new ClassLikeDetails();
    }

    /**
     * Writes a property of $details, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setDetail(string $name, mixed $value): void
    {
        if ($this->details === null) {
            static $defaults = null;
            $defaults ??= new ClassLikeDetails();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownDetails()->{$name} = $value;
    }

    public function __clone()
    {
        if ($this->magic !== null) {
            $this->magic = clone $this->magic;
        }

        if ($this->details !== null) {
            $this->details = clone $this->details;
        }
    }
}

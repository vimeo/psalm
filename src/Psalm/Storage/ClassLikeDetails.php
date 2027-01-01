<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Codebase\TypeTemplateLowerBounds;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Issue\CodeIssue;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Union;

/**
 * The properties of a class-like that few of them fill
 *
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ClassLikeDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * How the strings some members of the class hold start, as the scan found them, for the names of the keyed stores
     * of the taint analysis (see StringStartScanner)
     *
     * @internal
     * @var array<string, string>
     */
    public array $string_starts = [];

    /**
     * The `analysis_php_version_id` at which this native symbol became available, from an `@since`
     * tag on a stub class (e.g. 8_05_00 for a class tagged `@since 8.5`). Used to report the symbol
     * as undefined when analysing an older PHP version without a polyfill, while still keeping its
     * stubbed definition for analysis. Null when unversioned/user-defined. Propagates to the class's
     * own constants, methods and properties unless they carry a later `@since` of their own.
     */
    public ?int $since_php_version_id = null;

    /**
     * The literal message of a native #[\Deprecated] attribute, if any.
     *
     * @var non-empty-string|null
     */
    public ?string $deprecated_message = null;

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    /**
     * The subset of $suppressed_issues written in this class-like's own docblock, keyed by the
     * char offset of the issue name. Plugins append to $suppressed_issues, never to this, so only
     * these entries have a source location to report as unused.
     *
     * @var array<int, string>
     */
    public array $docblock_suppressed_issues = [];

    /**
     * Parent interfaces listed explicitly
     *
     * @var array<lowercase-string, string>
     */
    public array $direct_interface_parents = [];

    /**
     * @var array<lowercase-string, lowercase-string>
     */
    public array $trait_alias_map = [];

    /**
     * @var array<string, string>
     */
    public array $trait_alias_map_cased = [];

    /**
     * The trait an alias is qualified with (`use A { A::f as g; }`), by the alias name
     *
     * @var array<lowercase-string, lowercase-string>
     */
    public array $trait_alias_trait_map = [];

    /**
     * The traits whose method is not used because of `insteadof` (`use A, B { B::f insteadof A; }`),
     * by the method name
     *
     * @var array<lowercase-string, array<lowercase-string, true>>
     */
    public array $trait_excluded_methods = [];

    /**
     * @var array<lowercase-string, bool>
     */
    public array $trait_final_map = [];

    /**
     * @var array<string, ClassLikeAnalyzer::VISIBILITY_*>
     */
    public array $trait_visibility_map = [];

    /**
     * A `@psalm-capabilities` value that names imported type aliases, resolved into
     * {@see ClassLikeStorage::$capabilities} by the populator once every class is scanned.
     */
    public ?Union $capabilities_type = null;

    /**
     * The array property holding the properties of the objects of the class under their names, from
     * `@psalm-taint-property-bag` on the class or a class it extends (see PropertyBagTaints)
     */
    public ?string $taint_property_bag = null;

    /**
     * The methods the class-like takes from its traits that take parameter types from the methods they override in
     * it: a copy of the trait's method (see MethodSignatureInheritor)
     *
     * @var array<lowercase-string, MethodStorage>
     */
    public array $inheriting_trait_methods = [];

    /**
     * The taints a read of each property of the objects of the class is a source of, by name: those of its
     * `@psalm-taint-source`, or else those of the property it overrides or implements (set by the populator)
     *
     * @internal
     * @var array<string, int>
     */
    public array $property_taint_sources = [];

    public ?Union $inheritors = null;

    /**
     * Whether each template is declared with `@template-covariant`. `false` doesn't mean invariant: a contravariant
     * template is `false` here too. Read the variance of a template with getTemplateVariance().
     *
     * @var array<int, bool>|null
     */
    public ?array $template_covariants = null;

    /**
     * The offsets of the templates declared with `@template-contravariant`. Read the variance of a template with
     * getTemplateVariance().
     *
     * @var array<int, true>|null
     */
    public ?array $template_contravariants = null;

    /**
     * The templates declared with `@psalm-purity-template` (capability sets); the others are type templates.
     *
     * @var array<string, true>
     */
    public array $purity_templates = [];

    /**
     * What a template left out of a use of the class stands for: the declared default of a type template, in which
     * earlier templates stand for their arguments (`@template T of Bound = Default`), or the default of a purity
     * template (`@psalm-purity-template C(pure) <= io`), else its upper bound. Subclasses not binding it get it, as do
     * uses like `Foo<A>` leaving out trailing type templates, but not a use without type arguments (`Foo`).
     *
     * @var array<string, Union>
     */
    public array $template_defaults = [];

    /**
     * Where each declared type template default is, for the issues about it.
     *
     * @var array<string, CodeLocation>
     */
    public array $template_default_locations = [];

    /**
     * The lower bound of each purity template that has one (`@psalm-purity-template write-props <= C`):
     * what every value of the template requires, so the methods depending on it get these
     * capabilities unconditionally, and subclasses may not bind it to less.
     *
     * @see self::$type_template_lower_bounds for the lower bounds of type templates
     * @var array<string, CapabilitySet>
     */
    public array $template_lower_bounds = [];

    /**
     * The lower bound of each type template that has one (`@template T super Cat`), as declared: a value of it fits
     * the template whatever type the template stands for, and a type argument of the template must be a supertype of
     * it. The analysis reads the lower bounds expanded, from the codebase's index of them.
     *
     * @see TypeTemplateLowerBounds
     * @see self::$template_lower_bounds for the lower bounds of purity templates
     * @see TemplateResult::$lower_bounds for the types a call infers for templates, unrelated
     * @var array<string, Union>
     */
    public array $type_template_lower_bounds = [];

    /**
     * A map of which generic classlikes are extended or implemented by this class or interface.
     *
     * This is only used in the populator, which poulates the $template_extended_params property below.
     *
     * @internal
     * @var array<lowercase-string, non-empty-array<int, Union>>|null
     */
    public ?array $template_extended_offsets = null;

    /**
     * The offsets of the `*` arguments in $template_extended_offsets, which stand for the bound of the template
     *
     * @internal
     * @var array<lowercase-string, non-empty-list<int>>
     */
    public array $template_extended_star_offsets = [];

    /**
     * @var array<lowercase-string, int>|null
     */
    public ?array $template_type_extends_count = null;

    /**
     * @var array<lowercase-string, int>|null
     */
    public ?array $template_type_implements_count = null;

    public ?Union $yield = null;

    public ?string $declaring_yield_fqcn = null;

    /**
     * @var array<lowercase-string, int>|null
     */
    public ?array $template_type_uses_count = null;

    /**
     * @var array<string, true>
     */
    public array $invalid_dependencies = [];

    /**
     * @var list<CodeIssue>
     */
    public array $docblock_issues = [];

    /**
     * @var array<string, ClassTypeAlias>
     */
    public array $type_aliases = [];

    /** How the arguments of the methods can be passed, unless a method has its own tag */
    public ?NamedArguments $named_arguments = null;

    public ?string $extension_requirement = null;

    /**
     * The type arguments of the class `@psalm-require-extends` names, in the templates of the trait
     */
    public ?TGenericObject $extension_requirement_type = null;

    /**
     * The type arguments of the interfaces `@psalm-require-implements` names, in the templates of the trait
     *
     * @var array<string, TGenericObject>
     */
    public array $implementation_requirement_types = [];

    /**
     * @var array<int, string>
     */
    public array $implementation_requirements = [];

    /**
     * @var array<string, EnumCaseStorage>
     */
    public array $enum_cases = [];

    /**
     * @var 'int'|'string'|null
     */
    public ?string $enum_type = null;
}

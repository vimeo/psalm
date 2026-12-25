<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use Psalm\Exception\DocblockParseException;
use Psalm\Storage\Capabilities;
use Psalm\Storage\NamedArguments;
use Psalm\Storage\TemplateVariance;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ClassLikeDocblockComment
{
    /**
     * What is wrong with the tags that can't be read
     *
     * @var list<DocblockParseException>
     */
    public array $errors = [];

    /**
     * Whether or not the class is deprecated
     */
    public bool $deprecated = false;

    /**
     * Whether or not the class is internal
     */
    public bool $internal = false;

    /**
     * Whether or not the class is final
     */
    public bool $final = false;

    /**
     * If set, the class is internal to the given namespace.
     *
     * @var list<non-empty-string>
     */
    public array $psalm_internal = [];

    /**
     * @var string[]
     */
    public array $mixins = [];

    /**
     * @var array<int, array{string, ?string, ?string, TemplateVariance, int}>
     */
    public array $templates = [];

    /**
     * The default of each type template that has one (`@template T of Bound = Default`), and its line.
     *
     * @var array<string, array{type: string, line_number: int}>
     */
    public array $template_defaults = [];

    /**
     * The lower bound of each template that has one (`@template T super Lower`), and its line.
     *
     * @var array<string, array{type: string, line_number: int}>
     */
    public array $template_lower_bounds = [];

    /**
     * The names of the templates declared with `@psalm-purity-template`, whose values are
     * capability sets.
     *
     * @var list<string>
     */
    public array $purity_templates = [];

    /**
     * The default of each purity template that has one, for subclasses that do not bind it.
     *
     * @var array<string, string>
     */
    public array $purity_template_defaults = [];

    /**
     * The lower bound of each purity template that has one: what every value of it requires.
     *
     * @var array<string, string>
     */
    public array $purity_template_lower_bounds = [];

    /**
     * The values of `@psalm-capabilities` tags that are not plain capability lists: purity
     * types, resolved once the type aliases in scope are known.
     *
     * @var list<string>
     */
    public array $capabilities_expressions = [];

    /**
     * @var array<int, string>
     */
    public array $template_extends = [];

    /**
     * @var array<int, string>
     */
    public array $template_implements = [];

    public ?string $yield = null;

    /**
     * @var list<array{name: string, type: string, tag: 'property'|'property-read'|'property-write'}>
     */
    public array $properties = [];

    /**
     * The `@method` tags as written, by position in the file: reading them takes the type aliases of the class
     *
     * @var list<array{entry: string, offset: int, psalm_tag: bool}>
     */
    public array $methods = [];

    public ?bool $sealed_properties = null;

    public ?bool $sealed_methods = null;

    public bool $override_property_visibility = false;

    public bool $override_method_visibility = false;

    /**
     * A bitmask of {@see Capabilities} constants
     *
     * @var CapabilitySet
     */
    public int $capabilities = Capabilities::ALL;

    public bool $has_mutations_annotation = false;

    /** Whether the class has `@psalm-taint-specialize` */
    public bool $taint_specialize = false;

    /** Whether the class has `@psalm-cli-only` */
    public bool $cli_only = false;

    /** Whether the class has `@psalm-cli-only-instances` */
    public bool $cli_only_instances = false;

    /** The array property `@psalm-taint-property-bag` says holds the properties of the objects under their names */
    public ?string $taint_property_bag = null;

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    /**
     * @var list<array{line_number:int,start_offset:int,end_offset:int,parts:list<string>}>
     */
    public array $imported_types = [];

    public ?string $inheritors = null;

    public bool $consistent_constructor = false;

    public bool $consistent_templates = false;

    /** How the arguments of the methods can be passed */
    public ?NamedArguments $named_arguments = null;

    public bool $stub_override = false;

    public ?string $extension_requirement = null;

    /**
     * @var array<int, string>
     */
    public array $implementation_requirements = [];

    public ?string $description = null;

    public bool $public_api = false;
}

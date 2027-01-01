<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Internal\Codebase\TypeTemplateLowerBounds;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Issue\CodeIssue;
use Psalm\Type\Union;

/**
 * What few function-likes have
 *
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class FunctionLikeDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The signatures of the `@psalm-overload` tags, in the order of the docblock
     *
     * @var list<MethodStorage>
     */
    public array $overloads = [];

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    /**
     * The subset of $suppressed_issues written in this function-like's own docblock, keyed by the
     * char offset of the issue name. Plugins append to $suppressed_issues, never to this, so only
     * these entries have a source location to report as unused.
     *
     * @var array<int, string>
     */
    public array $docblock_suppressed_issues = [];

    /**
     * @var array<string, Union>
     */
    public array $defined_constants = [];

    /**
     * The globals the body binds with `global` or writes through `$GLOBALS['name']`, by variable id
     *
     * @var array<string, bool>
     */
    public array $global_variables = [];

    /**
     * @var array<string, Union>
     */
    public array $global_types = [];

    /**
     * @var array<string, DocblockTypeLocation>
     */
    public array $global_type_locations = [];

    /**
     * What each template with a default (`@template T of Bound = Default`) is when a call does not infer it, the
     * earlier templates of the function-like and those of its class standing for what they are at the call.
     *
     * @var array<string, Union>
     */
    public array $template_defaults = [];

    /**
     * Where each template default is, for the issues about it.
     *
     * @var array<string, CodeLocation>
     */
    public array $template_default_locations = [];

    /**
     * The lower bound of each template that has one (`@template T super Cat`), as declared: what a call infers for the
     * template includes it, and a value of it fits the template in the function-like. The analysis reads the lower
     * bounds expanded, from the codebase's index of them.
     *
     * @see TypeTemplateLowerBounds
     * @see TemplateResult::$lower_bounds for the types a call infers for templates, unrelated
     * @var array<string, Union>
     */
    public array $type_template_lower_bounds = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $assertions = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $if_true_assertions = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $if_false_assertions = [];

    /**
     * @var list<CodeIssue>
     */
    public array $docblock_issues = [];

    /**
     * @var array<string, CodeLocation>
     */
    public array $unused_docblock_parameters = [];

    /**
     * The properties of the objects its parameters (and, of a closure, its captured variables) hold that the body
     * writes, by variable name: true when it assigns the property itself, false when it only writes items or
     * properties of what it holds. Of a method, `this` has those that the closures it passes to a call write.
     *
     * @var array<string, array<string, bool>>
     */
    public array $param_property_mutations = [];

    /**
     * The static properties the body assigns, directly or through the methods it calls: `self::$name`,
     * `static::$name` and `parent::$name` as written, `lowercased class::$name` for a named class (the names of
     * the called methods are translated to the class they were called on), and whether the property itself is
     * assigned, not only items of it
     *
     * @var ?array<string, bool>
     */
    public ?array $static_property_mutations = null;

    /**
     * A `@psalm-capabilities` value that names imported type aliases, resolved into
     * {@see self::$capabilities} by the populator once every class is scanned.
     */
    public ?Union $capabilities_type = null;

    /**
     * The capabilities a call requires depending on its arguments (`@psalm-capabilities ($id is null ? io : pure)`),
     * each a conditional over parameters: a call requires the branch its arguments select (see
     * CallPurityResolver::getOwnCapabilities()). {@see self::$capabilities} includes every branch: it is what the
     * body may do, and what is required where there is no call to select one.
     *
     * @var list<Union>
     */
    public array $conditional_capabilities = [];

    /**
     * The capabilities declared besides {@see self::$conditional_capabilities}, which a call requires whatever its
     * arguments
     *
     * @var CapabilitySet
     */
    public int $unconditional_capabilities = Capabilities::ALL;

    /**
     * Names of the templates (function-level or class-level) this function-like inherits
     * its purity from (`@psalm-purity-from-template T`): purity templates declared with
     * `@psalm-purity-template`, or type templates bound to a closure/callable type. The
     * capabilities a call needs are {@see self::$capabilities} plus those of the closures
     * the templates are bound to at that call.
     *
     * @var list<string>
     */
    public array $purity_from_templates = [];

    /**
     * The `analysis_php_version_id` at which this native function/method became available, if it
     * comes from a version-specific stub or carries an `@since x.y` tag (e.g. 8_05_00). Used to
     * report it as undefined when analysing an older PHP version without a polyfill, while still
     * keeping its stubbed signature for analysis. Null when unversioned/user-defined.
     */
    public ?int $since_php_version_id = null;

    /** How the arguments can be passed */
    public ?NamedArguments $named_arguments = null;

    /**
     * @var list<array{fqn: non-empty-string, params: array<int>, return: bool}>|null
     */
    public ?array $proxy_calls = [];

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    /**
     * How what the function returns starts, for the names of the keyed stores (see StringStartScanner)
     *
     * @internal
     */
    public ?string $return_string_start = null;
}

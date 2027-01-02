<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Aliases;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\LegacySyntax;
use Psalm\Type\Union;

/**
 * @api
 */
final class FileStorage
{
    use CustomMetadataTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @var array<lowercase-string, string>
     */
    public array $classlikes_in_file = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $referenced_classlikes = [];

    /**
     * The classes plugins queued for scanning when they got the class-likes of the file, with the arguments of
     * Codebase::queueClassLikeForScanning(). The code of the file does not refer to them.
     *
     * @internal
     * @var array<string, array{analyze_too: bool, store_failure: bool}>
     */
    public array $classlikes_queued_by_plugins = [];

    /**
     * The extensions whose stubs declare the functions the code calls, the constants it fetches and the symbols its
     * strings name
     *
     * @var array<string, true>
     */
    public array $referenced_extensions = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $required_classes = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $required_interfaces = [];

    /**
     * The $referenced_classlikes, $required_classes, $required_interfaces and $required_file_paths that only the bodies
     * of functions and methods give: a scan that skips them doesn't queue those
     *
     * @internal
     * @var array<lowercase-string, string>
     */
    public array $references_of_bodies = [];

    /**
     * The classes whose constants and imported type aliases the declarations of the file use (class constants, enum
     * case values, parameter defaults, `@psalm-import-type`): a change to one of them changes those declarations where
     * they are read, so the file depends on it as on a parent
     *
     * @var array<lowercase-string, string>
     */
    public array $classlikes_used_in_declarations = [];

    /**
     * @var array<string, FunctionStorage>
     */
    public array $functions = [];

    /** @var array<string, string> */
    public array $declaring_function_ids = [];

    /**
     * @var array<string, Union>
     */
    public array $constants = [];

    /** @var array<string, string> */
    public array $declaring_constants = [];

    /**
     * The types with which a deep scan of the file makes the constants known everywhere if it is autoloaded: also those
     * its functions and methods define, and the last type of a constant that is defined more than once
     *
     * @internal
     * @var array<string, Union>
     */
    public array $registered_constants = [];

    /**
     * Whether a function or a method of the file declares a function, a class, an alias of one or, with
     * hoistConstants, a constant: a scan that skips their bodies gives other storages
     *
     * @internal
     */
    public bool $has_declarations_in_bodies = false;

    /**
     * The constants declared here with @deprecated or #[\Deprecated]
     *
     * @var array<string, true>
     */
    public array $deprecated_constants = [];

    /**
     * The values of the constants whose types depend on classes, e.g. enum cases, resolved when they are fetched
     *
     * @var array<string, UnresolvedConstantComponent>
     */
    public array $unresolved_constants = [];

    /** @var array<lowercase-string, string> */
    public array $required_file_paths = [];

    /**
     * What the include paths of the file were resolved with that its contents don't tell: the values of constants and
     * globals, and the files that relative paths name. The storage is only reused from the cache while they are the
     * same (see IncludeAnalyzer::hasCurrentIncludePaths()).
     *
     * @internal
     * @var array<'constant'|'global'|'file', array<array-key, ?string>>
     */
    public array $include_path_lookups = [];

    /** @var array<lowercase-string, string> */
    public array $required_by_file_paths = [];

    public bool $populated = false;

    public bool $deep_scan = false;

    /**
     * Branching nodes (conditions, loops, boolean operators, ...) in the function-like with the most of them, or in
     * the file's global code if that has more; counted only by a deep scan. Used to estimate how long the file takes
     * to analyse.
     *
     * @internal
     */
    public int $max_function_branches = 0;

    /**
     * Whether the file has statements other than functions, classes and includes, `use` and `declare` among them
     */
    public bool $has_extra_statements = false;

    /**
     * The files it includes if it does nothing else than declaring functions and classes, null otherwise. The path is
     * empty for an include Psalm can't resolve.
     *
     * @var list<string>|null
     */
    public ?array $only_includes = null;

    public bool $has_visitor_issues = false;

    /**
     * Whether the file declares strict_types
     */
    public bool $strict_types = false;

    /**
     * What the code outside classes gives the constructors it calls, for the names of the keyed stores of the taint
     * analysis (see StringStartScanner)
     *
     * @internal
     * @var array<string, string>
     */
    public array $string_starts = [];

    /**
     * @var list<CodeIssue>
     */
    public array $docblock_issues = [];

    /**
     * The LegacySyntax issues of the file's docblocks, each with the issues suppressed where it is
     *
     * @var list<array{LegacySyntax, array<array-key, string>}>
     */
    public array $legacy_syntax_issues = [];

    /**
     * Issues found while scanning the file, reported when it is analysed
     *
     * @internal
     * @var list<CodeIssue>
     */
    public array $scan_issues = [];

    /**
     * @var array<string, TypeAlias>
     */
    public array $type_aliases = [];

    /**
     * The type aliases each class-like of the file defines or imports, by its lowercase name: two class-likes may have
     * aliases of the same name, which $type_aliases holds only one of
     *
     * @internal
     * @var array<lowercase-string, array<string, TypeAlias>>
     */
    public array $classlike_type_aliases = [];

    /**
     * The `@psalm-import-type` of each class-like of the file, by its name: two classes may import an alias of the
     * same name
     *
     * @var array<string, list<LinkableTypeAlias>>
     */
    public array $type_imports = [];

    /**
     * @var array<string, string>
     */
    public array $classlike_aliases = [];

    /**
     * The class-likes the file declares under `if (false)`, for the tools that read the code: PHP never declares them
     *
     * @var array<lowercase-string, true>
     */
    public array $never_declared_classlikes = [];

    /**
     * The names a class_alias() call of the file gives a class, whatever it aliases, and even in code psalm skips
     *
     * @var array<lowercase-string, true>
     */
    public array $possible_class_aliases = [];

    /**
     * Whether the file may call class_alias() with a name psalm doesn't know: an alias that isn't a literal, an
     * unpacked argument, or class_alias as a callable
     */
    public bool $has_dynamic_class_alias = false;

    /**
     * The names of the global constants the `const` statements and the define() calls of the file declare, with
     * their namespaces in lowercase, even in code psalm skips, and how many times
     *
     * @var array<string, positive-int>
     */
    public array $declared_constants = [];

    /**
     * Whether the file may call define() with a name psalm doesn't know: a name that isn't a literal, an unpacked
     * argument, or define as a callable
     */
    public bool $has_dynamic_define = false;

    /**
     * The variables of the global scope the code of the file may read or write from elsewhere: those it declares
     * `global` and those it uses in `$GLOBALS`
     *
     * @var array<string, true>
     */
    public array $global_variables = [];

    /**
     * Whether the code of the file may read or write a variable of the global scope psalm doesn't know:
     * `global $$name`, `$GLOBALS[$name]` or `$GLOBALS` itself
     */
    public bool $has_dynamic_global = false;

    public ?Aliases $aliases = null;

    /** @var Aliases[] */
    public array $namespace_aliases = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(public string $file_path)
    {
    }
}

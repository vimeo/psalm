<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\LegacySyntax;
use Psalm\Type\Union;

/**
 * The properties of a file that few of them fill
 *
 * @api
 */
final class FileDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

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
     * The classes whose constants and imported type aliases the declarations of the file use (class constants, enum
     * case values, parameter defaults, `@psalm-import-type`): a change to one of them changes those declarations where
     * they are read, so the file depends on it as on a parent
     *
     * @var array<lowercase-string, string>
     */
    public array $classlikes_used_in_declarations = [];

    /**
     * @var array<string, Union>
     */
    public array $constants = [];

    /**
     * The types with which a deep scan of the file makes the constants known everywhere if it is autoloaded: also those
     * its functions and methods define, and the last type of a constant that is defined more than once
     *
     * @internal
     * @var array<string, Union>
     */
    public array $registered_constants = [];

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
     * The names of the global constants the `const` statements and the define() calls of the file declare, with
     * their namespaces in lowercase, even in code psalm skips, and how many times
     *
     * @var array<string, positive-int>
     */
    public array $declared_constants = [];

    /**
     * The variables of the global scope the code of the file may read or write from elsewhere: those it declares
     * `global` and those it uses in `$GLOBALS`
     *
     * @var array<string, true>
     */
    public array $global_variables = [];
}

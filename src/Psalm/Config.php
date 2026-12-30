<?php

declare(strict_types=1);

namespace Psalm;

use Amp\Serialization\NativeSerializer;
use Amp\Serialization\Serializer;
use Closure;
use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use DOMAttr;
use DOMDocument;
use DOMElement;
use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psalm\CodeLocation\Raw;
use Psalm\Config\IssueHandler;
use Psalm\Config\ProjectFileFilter;
use Psalm\Config\TaintAnalysisFileFilter;
use Psalm\Exception\ConfigException;
use Psalm\Exception\ConfigNotFoundException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Composer;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\EventDispatcher;
use Psalm\Internal\Fork\IgbinarySerializer;
use Psalm\Internal\Fork\ThreadCount;
use Psalm\Internal\GzipSerializer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Lz4Serializer;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionResolver;
use Psalm\Internal\PluginFileReadSet;
use Psalm\Internal\PluginInitConfigs;
use Psalm\Internal\Provider\AddRemoveTaints\HtmlFunctionTainter;
use Psalm\Internal\Provider\AddRemoveTaints\JsonFunctionTainter;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Scanner\ExtensionStubSymbols;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\ZstdSerializer;
use Psalm\Issue\ArgumentIssue;
use Psalm\Issue\ClassConstantIssue;
use Psalm\Issue\ClassIssue;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ConfigIssue;
use Psalm\Issue\FunctionIssue;
use Psalm\Issue\MethodIssue;
use Psalm\Issue\PluginIssue;
use Psalm\Issue\PropertyIssue;
use Psalm\Issue\PropertyNotSetInConstructor;
use Psalm\Issue\VariableIssue;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\PluginFileExtensionsInterface;
use Psalm\Plugin\PluginFileReads;
use Psalm\Plugin\PluginFileReadsInterface;
use Psalm\Plugin\PluginFixableIssuesInterface;
use Psalm\Plugin\PluginInitConfig;
use Psalm\Plugin\PluginInitContext;
use Psalm\Plugin\PluginInitInterface;
use Psalm\Plugin\PluginInterface;
use Psalm\Plugin\Shepherd;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Type\TaintKind;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use RuntimeException;
use SimpleXMLElement;
use SplFileInfo;
use Symfony\Component\Filesystem\Path;
use Throwable;
use UnexpectedValueException;
use stdClass;

use function array_any;
use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pad;
use function array_pop;
use function array_shift;
use function array_values;
use function assert;
use function basename;
use function chdir;
use function class_exists;
use function class_implements;
use function class_parents;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function flock;
use function fopen;
use function function_exists;
use function get_debug_type;
use function get_defined_constants;
use function get_defined_functions;
use function getcwd;
use function getenv;
use function glob;
use function hash;
use function hash_file;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function in_array;
use function interface_exists;
use function is_a;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_readable;
use function is_resource;
use function is_scalar;
use function is_string;
use function is_writable;
use function json_decode;
use function json_last_error;
use function json_last_error_msg;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function ltrim;
use function mkdir;
use function phpversion;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function realpath;
use function reset;
use function rmdir;
use function rtrim;
use function scandir;
use function simplexml_import_dom;
use function sort;
use function spl_autoload_functions;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function usleep;
use function version_compare;

use const DIRECTORY_SEPARATOR;
use const GLOB_NOSORT;
use const JSON_ERROR_NONE;
use const LIBXML_ERR_ERROR;
use const LIBXML_ERR_FATAL;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;
use const LOCK_EX;
use const PHP_EOL;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_VERSION_ID;
use const PSALM_VERSION;
use const SCANDIR_SORT_NONE;
use const SORT_FLAG_CASE;
use const SORT_STRING;

/**
 * @api
 * @psalm-suppress PropertyNotSetInConstructor
 * @psalm-consistent-constructor
 */
final class Config
{
    /**
     * @var bool
     */
    public const INIT_PROJECT_FILES_NOW = false;

    /**
     * TestConfig overrides INIT_PROJECT_FILES_NOW through dg/bypass-finals, so Psalm must not fold it to `false`
     *
     * @internal
     * @psalm-pure
     */
    public function initProjectFilesNow(): bool
    {
        return static::INIT_PROJECT_FILES_NOW;
    }

    public const DEFAULT_BASELINE_NAME = 'psalm-baseline.xml';
    private const ZSTD_MINIMUM_VERSION = '0.15.0';

    private const DEFAULT_FILE_NAMES = [
        'psalm.xml',
        'psalm.xml.dist',
        'psalm.dist.xml',
    ];
    public const CONFIG_NAMESPACE = 'https://getpsalm.org/schema/config';
    public const REPORT_INFO = 'info';
    public const REPORT_ERROR = 'error';
    public const REPORT_SUPPRESS = 'suppress';

    /**
     * The packages whose Psalm plugin is enabled when they are installed (see loadLibraryPlugins)
     */
    private const LIBRARY_PLUGIN_PACKAGES = [
        'webmozart/assert',
    ];

    /**
     * The first-party plugins, which Psalm requires, enabled when composer.json requires their library (see
     * loadLibraryPlugins): library => plugin class
     */
    private const FIRST_PARTY_PLUGINS = [
        'phpunit/phpunit' => 'Psalm\PhpUnitPlugin\Plugin',
        'mockery/mockery' => 'Psalm\MockeryPlugin\Plugin',
        'laravel/framework' => 'Psalm\LaravelPlugin\Plugin',
        'orchestra/testbench' => 'Psalm\LaravelPlugin\Plugin',
        'doctrine/orm' => 'Weirdan\DoctrinePsalmPlugin\Plugin',
        'doctrine/dbal' => 'Weirdan\DoctrinePsalmPlugin\Plugin',
        'doctrine/collections' => 'Weirdan\DoctrinePsalmPlugin\Plugin',
        'doctrine/persistence' => 'Weirdan\DoctrinePsalmPlugin\Plugin',
    ];

    /**
     * @var array<string>
     */
    public static array $ERROR_LEVELS = [
        self::REPORT_INFO,
        self::REPORT_ERROR,
        self::REPORT_SUPPRESS,
    ];

    /**
     * @var array
     */
    private const MIXED_ISSUES = [
        'MixedArgument',
        'MixedArrayAccess',
        'MixedArrayAssignment',
        'MixedArrayOffset',
        'MixedArrayTypeCoercion',
        'MixedAssignment',
        'MixedClone',
        'MixedFunctionCall',
        'MixedMethodCall',
        'MixedOperand',
        'MixedPropertyFetch',
        'MixedPropertyAssignment',
        'MixedReturnStatement',
        'MixedStringOffsetAssignment',
        'MixedArgumentTypeCoercion',
        'MixedPropertyTypeCoercion',
        'MixedReturnTypeCoercion',
    ];

    /**
     * The parents of the issues that don't follow the rules of getParentIssueType(), null for one without a parent
     */
    private const PARENT_ISSUE_TYPES = [
        'ImplementedParamTypeMismatch' => 'MoreSpecificImplementedParamType',
        'InvalidDocblockParamName' => 'InvalidDocblock',
        'InvalidLiteralArgument' => 'InvalidArgument',
        'NoValueGivenDocblockType' => 'NoValue',
        'PossibleRawObjectIteration' => 'RawObjectIteration',
        'PossiblyFalseReference' => null,
        'PossiblyNullReference' => 'NullReference',
        'PossiblyUndefinedArrayOffset' => null,
        'PossiblyUndefinedIntArrayOffset' => 'PossiblyUndefinedArrayOffset',
        'PossiblyUndefinedStringArrayOffset' => 'PossiblyUndefinedArrayOffset',
        'PossiblyUndefinedStringOffset' => null,
        'RedundantCastGivenDocblockType' => 'RedundantCast',
        'RedundantConditionGivenDocblockType' => 'RedundantCondition',
        'RedundantFunctionCallGivenDocblockType' => 'RedundantFunctionCall',
        'StringIncrement' => 'InvalidOperand',
        'TraitMethodSignatureMismatch' => 'MethodSignatureMismatch',
        'UndefinedDocblockClass' => 'UndefinedClass',
        'UndefinedInterfaceMethod' => 'UndefinedMethod',
        'UndefinedMagicMethod' => 'UndefinedMethod',
        'UndefinedMagicPropertyAssignment' => 'UndefinedPropertyAssignment',
        'UndefinedMagicPropertyFetch' => 'UndefinedPropertyFetch',
        'UninitializedProperty' => 'PropertyNotSetInConstructor',
        'UnusedClosureParam' => 'UnusedParam',
        'UnusedConstructor' => 'UnusedMethod',
        'UnusedForeachValue' => 'UnusedVariable',
    ];

    /**
     * These are special object classes that allow any and all properties to be get/set on them
     *
     * @var array<int, lowercase-string>
     */
    private array $universal_object_crates;

    /**
     * The classes and interfaces whose instances `==` compares by value, where `===` compares the instances
     *
     * @var list<lowercase-string>
     */
    private array $classes_compared_by_value = [
        'datetimeinterface',
        'datetimezone',
        'gmp',
        'bcmath\number',
    ];

    /**
     * @var static|null
     */
    private static $instance;

    /**
     * Whether or not to use types as defined in docblocks
     */
    public bool $use_docblock_types = true;

    /**
     * Whether or not to use types as defined in property docblocks.
     * This is distinct from the above because you may want to use
     * property docblocks, but not function docblocks.
     */
    public bool $use_docblock_property_types = false;

    /**
     * Whether using property annotations in docblocks should implicitly seal properties
     */
    public bool $docblock_property_types_seal_properties = true;

    /**
     * Whether or not to throw an exception on first error
     */
    public bool $throw_exception = false;

    /**
     * The directory to store PHP Parser (and other) caches
     *
     * @internal
     */
    public ?string $cache_directory = null;

    public bool $array_cache = true;

    private bool $cache_directory_initialized = false;

    /**
     * Whether the run only reads the cache: getCacheDirectory() then gives plugins no directory to write to
     *
     * @internal
     */
    public bool $read_only_cache = false;

    /**
     * The directory to store all Psalm project caches
     */
    public ?string $global_cache_directory = null;

    /**
     * The global cache directory, as a search of the project's directories finds it, when it exists
     */
    private ?string $searched_cache_directory = null;

    /**
     * Path to the autoader
     */
    public ?string $autoloader = null;

    protected ?ProjectFileFilter $project_files = null;

    private ?ProjectFileFilter $extra_files = null;

    /**
     * The base directory of this config file without trailing slash
     */
    public string $base_dir;

    public ?string $source_filename = null;

    /**
     * The `major.minor` PHP version the analysis assumes, null for the PHP version Psalm runs on. Part of the cache
     * hash, because what a scan reports depends on the PHP version.
     */
    public ?string $analysis_php_version = null;

    /**
     * The PHP version to assume as declared in the config file
     */
    private ?string $configured_php_version = null;

    /**
     * @var array<int, string>
     */
    private array $file_extensions = ['php'];

    /**
     * @var array<string, class-string<FileScanner>>
     */
    protected array $filetype_scanners = [];

    /**
     * @var array<string, class-string<FileAnalyzer>>
     */
    private array $filetype_analyzers = [];

    /**
     * @var array<string, string>
     */
    private array $filetype_scanner_paths = [];

    /**
     * @var array<string, string>
     */
    private array $filetype_analyzer_paths = [];

    /**
     * @var array<string, IssueHandler>
     */
    private array $issue_handlers = [];

    /**
     * @var array<int, string>
     */
    private array $mock_classes = [];

    /**
     * @var array<string, string>
     */
    private array $preloaded_stub_files = [];

    /**
     * @var array<string, string>
     */
    private array $stub_files = [];

    public bool $hide_external_errors = false;

    public bool $hide_all_errors_except_passed_files = false;

    public bool $allow_includes = true;

    public bool $ignore_include_side_effects = false;

    public bool $respect_include_once = false;

    /** @var 1|2|3|4|5|6|7|8 */
    public int $level = 1;

    public ?bool $show_mixed_issues = null;

    public bool $strict_binary_operands = true;

    public bool $allow_bool_to_literal_bool_comparison = true;

    public bool $strict_nullable_comparison = false;

    public bool $remember_property_assignments_after_call = true;

    public bool $use_igbinary = false;

    /** @var 'zstd'|'lz4'|'deflate'|'off' */
    public string $compressor = 'off';

    public bool $allow_string_standin_for_class = false;

    public bool $disable_suppress_all = true;

    /**
     * The classes of the issues that can't be suppressed (see isSuppressible())
     *
     * @var list<string>
     */
    public array $unsuppressible_issues = [];

    /**
     * The names of the issues that can't be suppressed, and of the classes of issues that can't all be
     *
     * @var array<string, true>
     */
    private array $unsuppressible_issue_types = [];

    /**
     * The classes of the issues a baseline can't hold (see isBaselinable())
     *
     * @var list<string>
     */
    public array $unbaselinable_issues = [];

    /**
     * The names of the issues a baseline can't hold, and of the classes of issues it can't hold all of
     *
     * @var array<string, true>
     */
    private array $unbaselinable_issue_types = [];


    public bool $use_phpdoc_method_without_magic_or_parent = false;

    public bool $use_phpdoc_property_without_magic_or_parent = false;

    public bool $skip_checks_on_unresolvable_includes = false;

    public bool $seal_all_methods = true;

    public bool $seal_all_properties = true;

    public bool $memoize_method_calls = false;

    public bool $hoist_constants = false;

    public bool $add_param_default_to_docblock_type = false;

    public bool $disable_var_parsing = false;

    public bool $check_for_throws_docblock = false;

    public bool $check_for_throws_in_global_scope = false;

    public bool $ignore_internal_falsable_issues = false;

    public bool $ignore_internal_nullable_issues = false;

    /**
     * @var array<string, bool>
     */
    public array $ignored_exceptions = [];

    /**
     * @var array<string, bool>
     */
    public array $ignored_exceptions_in_global_scope = [];

    /**
     * @var array<string, bool>
     */
    public array $ignored_exceptions_and_descendants = [];

    /**
     * @var array<string, bool>
     */
    public array $ignored_exceptions_and_descendants_in_global_scope = [];

    public bool $infer_property_types_from_constructor = true;

    public bool $ensure_array_string_offsets_exist = false;

    public bool $ensure_array_int_offsets_exist = false;

    public bool $ensure_string_offsets_exist = false;

    public bool $strict_optional_callable_params = false;

    public bool $ensure_override_attribute = true;

    public bool $suggest_purity_annotations = false;

    public bool $report_missing_iterable_value_type = false;

    public bool $assume_getters_mutation_free = true;

    /**
     * @var array<lowercase-string, bool>
     */
    public array $forbidden_functions = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $forbidden_function_messages = [];
    /**
     * @var array<string, bool>
     */
    public array $forbidden_constants = [];

    public bool $find_unused_code = true;

    public bool $mark_all_non_internal_code_as_api = false;

    public bool $find_unused_variables = false;

    public bool $find_unused_psalm_suppress = false;

    public bool $find_unused_baseline_entry = true;

    /**
     * Whether --set-baseline may run: when false, the baseline only shrinks with --update-baseline
     */
    public bool $allow_add_baseline_entries = true;

    public bool $find_unused_issue_handler_suppression = true;

    public bool $run_taint_analysis = true;

    public bool $use_phpstorm_meta_path = true;

    /**
     * Whether to load the stubs of the libraries the analysed code uses (see visitStubFiles())
     */
    public bool $load_library_stubs = true;

    /**
     * Whether to enable the plugins the installed packages of LIBRARY_PLUGIN_PACKAGES ship
     */
    public bool $load_library_plugins = true;

    /**
     * The directory of the library stubs, `<vendor>/<package>.phpstub`: by default Psalm's `stubs/libraries`
     */
    public ?string $library_stubs_dir = null;

    /**
     * @var array<string, array<string, array{list<string>, list<lowercase-string>, ?string}>> the library
     *     stubs of each set of stub files, by the hash of their paths and contents, with their class-likes, functions
     *     and optional package version constraint
     */
    private static array $library_stubs = [];

    public bool $resolve_from_config_file = true;

    public bool $restrict_return_types = false;

    public bool $limit_method_complexity = false;

    public bool $literal_array_key_check = false;

    public bool $all_functions_global = false;

    public bool $all_constants_global = false;

    public bool $force_jit = false;

    public int $max_graph_size = 200;

    public int $max_avg_path_length = 70;

    public int $max_shaped_array_size = 100;

    /**
     * How many array shapes a union keeps apart before combining them into one
     */
    public int $max_disjoint_shapes = 8;

    public float $long_scan_warning = 10.0;

    /**
     * The type coverage in percent below which a full run fails, with at most two decimals: from the minTypeCoverage
     * attribute, the --min-type-coverage option, or set through the API
     */
    public ?float $min_type_coverage = null;

    /**
     * @var string[]
     */
    public array $plugin_paths = [];

    /**
     * @var array<array{class:string,config:?SimpleXMLElement}>
     */
    private array $plugin_classes = [];

    public bool $allow_internal_named_arg_calls = true;

    public bool $allow_named_arg_calls = true;

    /** @var array<string, mixed> */
    private array $predefined_constants = [];

    /**
     * The predefined constants as collected, whatever forgetPredefinedConstants() removed since
     *
     * @var array<string, mixed>
     */
    private array $collected_constants = [];

    /** @var array<callable-string, bool> */
    private array $predefined_functions = [];

    /**
     * The packages the project depends on, read from its composer.json and vendor/composer/installed.json when null
     *
     * @var array<lowercase-string, true>|null
     */
    private ?array $project_packages = null;

    /** @var array<string, true>|null */
    private ?array $unrequired_package_paths = null;

    /** @var array<string, bool> */
    private array $in_unrequired_package = [];

    /** @var list<ClassLoader> $autoloaders */
    private array $autoloaders = [];

    /**
     * The class loaders registered by the file of the `autoloader` config attribute
     *
     * @var list<ClassLoader>
     */
    private array $config_autoloader_class_loaders = [];

    public string $hash = '';

    /** Whether loading a config adds the paths passed on the command line to its project files */
    private static bool $add_command_line_paths = false;

    public ?string $error_baseline = null;

    public bool $include_php_versions_in_error_baseline = false;

    /**
     * Whether Plugin\Shepherd sends the results of the analysis to the endpoint
     *
     * @internal
     */
    public bool $report_to_shepherd = false;

    /**
     * @internal
     */
    public string $shepherd_endpoint = 'https://shepherd.dev/hooks/psalm';

    /**
     * @var array<string, string>
     */
    public array $globals = [];

    public int $max_string_length = 1_000;

    private ?IncludeCollector $include_collector = null;

    private ?TaintAnalysisFileFilter $taint_analysis_ignored_files = null;

    /**
     * The custom taints declared in `<taintAnalysis><taints>` => the aliases of built-in taints each is added to
     *
     * @var array<string, list<string>>
     */
    public array $custom_taints = [];

    /**
     * @var bool whether to emit a backtrace of emitted issues to stderr
     */
    public bool $debug_emitted_issues = false;

    private bool $report_info = true;

    public EventDispatcher $eventDispatcher;

    /** @var list<ConfigIssue> */
    public array $config_issues = [];

    /**
     * @var 'default'|'never'|'always'
     */
    public string $trigger_error_exits = 'default';

    /**
     * @var string[]
     */
    public array $internal_stubs = [];

    /** @var ?int<1, max> */
    public ?int $threads = null;
    /** @var ?int<1, max> */
    public ?int $scan_threads = null;

    /**
     * A `-N` or `N%` setting of threads, resolved against the CPUs when Psalm starts
     *
     * @internal
     * @var ?non-empty-string
     */
    public ?string $relative_threads = null;

    /**
     * @internal
     * @var ?non-empty-string
     */
    public ?string $relative_scan_threads = null;

    /**
     * The extensions the project declares, by their Composer name without `ext-` (`mbstring`, `zend-opcache`): those
     * composer.json requires (also for development) or suggests, those its installed packages provide or replace
     * (polyfills), and those `<enableExtensions>` lists. Null without a composer.json, which turns off
     * MissingExtensionRequirement.
     *
     * @var array<string, true>|null
     */
    public ?array $declared_extensions = null;

    /**
     * The lowest PHP version the `php` requirement of composer.json allows, as an id (`70300`), or null when it doesn't
     * constrain it. An extension only needs no declaration if every PHP version from this one on builds it in.
     */
    public ?int $lowest_composer_php_version_id = null;

    /**
     * The extensions `<enableExtensions>` lists, by their Composer name, which every package declares.
     *
     * @var array<string, true>
     */
    private array $enabled_extensions = [];

    /**
     * The packages installed in the project (in its installed.json or composer.lock), by lowercase name: the
     * packages they require, the extensions they provide or replace, and their installed version if known.
     *
     * @var array<lowercase-string, array{
     *     require: list<lowercase-string>,
     *     extensions: array<string, true>,
     *     version: ?string,
     * }>
     */
    private array $installed_composer_packages = [];

    /**
     * The packages of a monorepo, by the directories of their composer.json below the root of the project (see
     * getComposerPackageOf()): their declared extensions and the lowest PHP version they allow. Null for a directory
     * in no package, or in one Psalm can't read, whose files take those of the project.
     *
     * @var array<string, array{extensions: array<string, true>, lowest_php_version_id: ?int}|null>
     */
    private array $composer_packages = [];

    /** The vendor directory of the project, for getComposerPackageOf() */
    private ?string $project_vendor_dir = null;

    /**
     * The extensions Psalm has a stub for in stubs/extensions, by name (without `ext-`). Values:
     *  - true: composer.json requires the extension, or `<enableExtensions>` lists it: its stub is loaded
     *  - false: its stub isn't loaded, for a test of a class the callmap describes
     *  - null: neither: its stub is loaded if the scanned code uses one of its symbols, or by the language server
     *
     * @psalm-readonly-allow-private-mutation
     * @var array<string, bool|null>
     */

    public array $php_extensions = [
        "amqp" => null,
        "apcu" => null,
        "curl" => null,
        "decimal" => null,
        "dom" => null,
        "ds" => null,
        "ffi" => null,
        "geos" => null,
        "gmp" => null,
        "ibm_db2" => null,
        "imagick" => null,
        "inotify" => null,
        "interbase" => null,
        "intl" => null,
        "ldap" => null,
        "lz4" => null,
        "mcrypt" => null,
        "memcache" => null,
        "memcached" => null,
        "mongodb" => null,
        "mysqli" => null,
        "oci8" => null,
        "openssl" => null,
        "pdo" => null,
        "pgsql" => null,
        "protobuf" => null,
        "random" => null,
        "rdkafka" => null,
        "redis" => null,
        "simplexml" => null,
        "snmp" => null,
        "soap" => null,
        "sqlite" => null,
        "sqlsrv" => null,
        "xdebug" => null,
        "xhprof" => null,
        "zip" => null,
        "zstd" => null,
    ];

    /**
     * A list of php extensions described in CallMap Psalm files, by their Composer name (without `ext-`),
     * as opposite to stub files loaded by condition (see stubs/extensions dir): those of
     * dictionaries/autogen/CallMapExtensions_*.php, and those that declare no symbol, like mysqlnd.
     *
     * @see https://www.php.net/manual/en/extensions.membership.php
     * @var list<non-empty-string>
     * @readonly
     */
    public array $php_extensions_supported_by_psalm_callmaps = [
        'apache',
        'bcmath',
        'bz2',
        'calendar',
        'core',
        'ctype',
        'curl',
        'date',
        'dba',
        'dom',
        'enchant',
        'ev',
        'event',
        'exif',
        'fileinfo',
        'filter',
        'ftp',
        'gd',
        'gettext',
        'gmp',
        'grpc',
        'hash',
        'ibm_db2',
        'iconv',
        'igbinary',
        'imap',
        'intl',
        'json',
        'ldap',
        'libxml',
        'mbstring',
        'mhash',
        'mysqli',
        'mysqlnd',
        'oci8',
        'odbc',
        'opcache',
        'openssl',
        'pcntl',
        'pcre',
        'pdo',
        'pdo_dblib',
        'pdo_firebird',
        'pdo_mysql',
        'pdo_oci',
        'pdo_odbc',
        'pdo_pgsql',
        'pdo_sqlite',
        'pgsql',
        'phar',
        'phpdbg',
        'posix',
        'pspell',
        'readline',
        'redis',
        'reflection',
        'session',
        'shmop',
        'snmp',
        'soap',
        'sockets',
        'sodium',
        'spl',
        'sqlite3',
        'ssh2',
        'standard',
        'swoole',
        'sysvmsg',
        'sysvsem',
        'sysvshm',
        'tidy',
        'tokenizer',
        'uri',
        'uv',
        'xml',
        'xmlreader',
        'xmlrpc',
        'xmlwriter',
        'xsl',
        'zend-opcache',
        'zip',
        'zlib',
        'zmq',
        'zookeeper',
    ];

    /**
     * A list of php extensions required by the project that aren't fully supported by Psalm.
     *
     * @var array<string, true>
     */
    public array $php_extensions_not_supported = [];

    /**
     * @var array<class-string, PluginInterface>
     */
    private array $plugins = [];

    /**
     * The class each loaded plugin file registers, by the path the file was given as
     *
     * @internal
     * @var array<string, class-string>
     */
    public array $file_plugin_classes = [];

    private ?PluginFileReadSet $plugin_file_reads = null;

    /** @var list<string> */
    public array $config_warnings = [];

    /**
     * The extension of each loaded stub of stubs/extensions, by the path the scanner gives it
     *
     * @var array<string, string>
     */
    private array $extension_stub_paths = [];

    /**
     * The stubs the config and the plugins add, by the path the scanner gives them
     *
     * @var array<string, true>
     */
    private array $user_stub_paths = [];

    /**
     * @internal
     * @psalm-mutation-free
     */
    protected function __construct()
    {
        self::$instance = $this;
        $this->eventDispatcher = new EventDispatcher();
        $this->universal_object_crates = [
            strtolower(stdClass::class),
        ];
    }

    /**
     * Gets a Config object from an XML file.
     *
     * Searches up a folder hierarchy for the most immediate config.
     *
     * @throws ConfigException if a config path is not found
     */
    public static function getConfigForPath(string $path, string $current_dir): Config
    {
        $config_path = self::locateConfigFile($path);

        if (!$config_path) {
            throw new ConfigNotFoundException('Config not found for path ' . $path);
        }

        return self::loadFromXMLFile($config_path, $current_dir);
    }

    /**
     * Searches up a folder hierarchy for the most immediate config.
     *
     * @throws ConfigException
     */
    public static function locateConfigFile(string $path): ?string
    {
        $dir_path = realpath($path);

        if ($dir_path === false) {
            throw new ConfigNotFoundException('Config not found for path ' . $path);
        }

        if (!is_dir($dir_path)) {
            $dir_path = dirname($dir_path);
        }

        do {
            foreach (self::DEFAULT_FILE_NAMES as $defaultFileName) {
                if (file_exists($maybe_path = $dir_path . DIRECTORY_SEPARATOR . $defaultFileName)) {
                    return $maybe_path;
                }
            }

            $dir_path = dirname($dir_path);
        } while (dirname($dir_path) !== $dir_path);

        return null;
    }

    /**
     * Creates a new config object from the file
     *
     * @throws ConfigException if the file can't be read, is empty or isn't a valid config
     */
    public static function loadFromXMLFile(string $file_path, string $current_dir): Config
    {
        if (!is_file($file_path) || !is_readable($file_path)) {
            throw new ConfigException('Cannot read the config file ' . $file_path);
        }

        $file_contents = file_get_contents($file_path);

        if ($file_contents === false) {
            throw new ConfigException('Cannot read the config file ' . $file_path);
        }

        if ($file_contents === '') {
            throw new ConfigException(
                'The config file ' . $file_path . ' is empty: delete it and run psalm --init to create a new one',
            );
        }

        try {
            $base_dir = dirname($file_path);
            if (Path::isRelative($base_dir)) {
                $base_dir = Path::makeAbsolute($base_dir, (string) getcwd());
            }

            $config = self::loadFromXML($base_dir, $file_contents, $current_dir, $file_path);
        } catch (ConfigException $e) {
            throw new ConfigException(
                'Problem parsing ' . $file_path . ":\n" . '  ' . $e->getMessage(),
                0,
                $e,
            );
        }

        return $config;
    }

    /**
     * Computes the hash to use for a cache folder from CLI flags and from the config file's xml contents
     *
     * @psalm-mutation-free
     */
    public function computeHash(): string
    {
        return hash(
            'xxh3',
            $this->hash . ':' . $this->level . ':'
                . ($this->analysis_php_version ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION),
        );
    }

    /**
     * Creates a new config object from an XML string
     *
     * @param  string|null      $current_dir Current working directory, if different to $base_dir
     * @param  non-empty-string $file_contents
     * @throws ConfigException
     */
    public static function loadFromXML(
        string $base_dir,
        string $file_contents,
        ?string $current_dir = null,
        ?string $file_path = null,
    ): Config {
        if ($current_dir === null) {
            $current_dir = $base_dir;
        }

        self::validateXmlConfig($base_dir, $file_contents);

        return self::fromXmlAndPaths($base_dir, $file_contents, $current_dir, $file_path);
    }

    private static function getDefaultCacheDirectory(): string
    {
        $xdg_cache_home = CliUtils::chosenByOperator(getenv('XDG_CACHE_HOME'));
        if ($xdg_cache_home !== false && $xdg_cache_home !== '') {
            return $xdg_cache_home . '/psalm';
        }

        $home = CliUtils::chosenByOperator(getenv('HOME'));
        if ($home === false || $home === '') {
            $home_drive = CliUtils::chosenByOperator(getenv('HOMEDRIVE'));
            $home_path = CliUtils::chosenByOperator(getenv('HOMEPATH'));
            $home = $home_drive !== false && $home_drive !== '' && $home_path !== false && $home_path !== ''
                ? $home_drive . $home_path
                : null;
        }

        // docker run --user sets HOME to "/", which is not a usable home
        if ($home !== null && $home !== '/') {
            $user_cache_dir = $home . '/.cache';
            $is_usable = file_exists($user_cache_dir)
                ? is_dir($user_cache_dir) && is_writable($user_cache_dir)
                : is_dir($home) && is_writable($home);

            if ($is_usable) {
                return $user_cache_dir . '/psalm';
            }
        }

        return sys_get_temp_dir() . '/psalm';
    }

    /**
     * @param non-empty-string $file_contents
     */
    private static function loadDomDocument(string $base_dir, string $file_contents): DOMDocument
    {
        $dom_document = new DOMDocument();

        // there's no obvious way to set xml:base for a document when loading it from string
        // so instead we're changing the current directory instead to be able to process XIncludes
        $oldpwd = getcwd();
        chdir($base_dir);

        $dom_document->loadXML($file_contents, LIBXML_NONET);
        $dom_document->xinclude(LIBXML_NOWARNING | LIBXML_NONET);

        /** @psalm-suppress PossiblyFalseArgument */
        chdir($oldpwd);
        return $dom_document;
    }

    /**
     * @param non-empty-string $file_contents
     * @throws ConfigException
     */
    private static function validateXmlConfig(string $base_dir, string $file_contents): void
    {
        $schema_path = dirname(__DIR__, 2). '/config.xsd';

        if (!file_exists($schema_path)) {
            throw new ConfigException('Cannot locate config schema');
        }

        // Enable user error handling
        $prev_xml_internal_errors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom_document = self::loadDomDocument($base_dir, $file_contents);

        $psalm_nodes = $dom_document->getElementsByTagName('psalm');

        $psalm_node = $psalm_nodes->item(0);

        if (!$psalm_node) {
            throw new ConfigException(
                'Missing psalm node',
            );
        }

        if (!$psalm_node->hasAttribute('xmlns')) {
            $psalm_node->setAttribute('xmlns', self::CONFIG_NAMESPACE);

            $old_dom_document = $dom_document;
            $old_file_contents = $old_dom_document->saveXML();
            $dom_document = self::loadDomDocument($base_dir, $old_file_contents);
        }

        $dom_document->schemaValidate($schema_path); // If it returns false it will generate errors handled below

        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev_xml_internal_errors);
        foreach ($errors as $error) {
            if ($error->level === LIBXML_ERR_FATAL || $error->level === LIBXML_ERR_ERROR) {
                throw new ConfigException(
                    'Error on line ' . $error->line . ":\n" . '    ' . $error->message,
                );
            }
        }
    }

    /**
     * @param list<string> $warnings
     * @return 'zstd'|'lz4'|'deflate'|'off'
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function resolveCompressor(string $requested, array &$warnings): string
    {
        $has_zstd = function_exists('zstd_compress') && function_exists('zstd_uncompress')
            && version_compare((string) phpversion('zstd'), self::ZSTD_MINIMUM_VERSION, '>=');
        $has_zlib = function_exists('gzinflate') && function_exists('gzdeflate');
        $automatic = $has_zstd ? 'zstd' : ($has_zlib ? 'deflate' : 'off');

        [$compressor, $missing] = match ($requested) {
            'zstd' => ['zstd', $has_zstd ? null : 'ext-zstd ' . self::ZSTD_MINIMUM_VERSION . ' or later'],
            'lz4' => [
                'lz4',
                function_exists('lz4_compress') && function_exists('lz4_uncompress') ? null : 'ext-lz4',
            ],
            'deflate' => ['deflate', $has_zlib ? null : 'ext-zlib'],
            'off' => ['off', null],
            default => [$automatic, null],
        };
        if ($missing === null) {
            return $compressor;
        }

        $warnings[] = $missing . ' is missing, '
            . ($automatic === 'off' ? 'cache compression disabled' : "using $automatic cache compression")
            . ' (compressor="' . $requested . '" in the config)';

        return $automatic;
    }

    /**
     * @param positive-int $line_number 1-based line number
     * @return int 0-based byte offset
     * @throws OutOfBoundsException
     * @psalm-pure
     */
    private static function lineNumberToByteOffset(string $string, int $line_number): int
    {
        if ($line_number === 1) {
            return 0;
        }

        $offset = 0;

        for ($i = 0; $i < $line_number - 1; $i++) {
            $newline_offset = strpos($string, "\n", $offset);
            if (false === $newline_offset) {
                throw new OutOfBoundsException(
                    'Line ' . $line_number . ' is not found in a string with ' . ($i + 1) . ' lines',
                );
            }
            $offset = $newline_offset + 1;
        }

        if ($offset > strlen($string)) {
            throw new OutOfBoundsException('Line ' . $line_number . ' is not found');
        }

        return $offset;
    }

    private static function processDeprecatedAttribute(
        DOMAttr $attribute,
        string $file_contents,
        self $config,
        string $config_path,
    ): void {
        $line = $attribute->getLineNo();
        assert($line > 0); // getLineNo() always returns non-zero for nodes loaded from file

        $offset = self::lineNumberToByteOffset($file_contents, $line);
        $attribute_start = strrpos($file_contents, $attribute->name, $offset - strlen($file_contents)) ?: 0;
        $attribute_end = $attribute_start + strlen($attribute->name) - 1;

        $config->config_issues[] = new ConfigIssue(
            'Attribute "' . $attribute->name . '" is deprecated '
            . 'and is going to be removed in the next major version',
            new Raw(
                $file_contents,
                $config_path,
                basename($config_path),
                $attribute_start,
                $attribute_end,
            ),
        );
    }

    private static function processDeprecatedElement(
        DOMElement $deprecated_element_xml,
        string $file_contents,
        self $config,
        string $config_path,
    ): void {
        $line = $deprecated_element_xml->getLineNo();
        assert($line > 0);

        $offset = self::lineNumberToByteOffset($file_contents, $line);
        $element_start = strpos($file_contents, $deprecated_element_xml->localName, $offset) ?: 0;
        $element_end = $element_start + strlen($deprecated_element_xml->localName) - 1;

        $config->config_issues[] = new ConfigIssue(
            'Element "' . $deprecated_element_xml->localName . '" is deprecated '
            . 'and is going to be removed in the next major version',
            new Raw(
                $file_contents,
                $config_path,
                basename($config_path),
                $element_start,
                $element_end,
            ),
        );
    }

    private static function processConfigDeprecations(
        self $config,
        DOMDocument $dom_document,
        string $file_contents,
        string $config_path,
    ): void {
        $config->config_issues = [];

        // Attributes to be removed in the next major version
        $deprecated_attributes = [];

        /** @var list<string> */
        $deprecated_elements = ['disableExtensions'];

        $psalm_element_item = $dom_document->getElementsByTagName('psalm')->item(0);
        assert($psalm_element_item !== null);
        $attributes = $psalm_element_item->attributes;

        foreach ($attributes as $attribute) {
            if (in_array($attribute->name, $deprecated_attributes, true)) {
                self::processDeprecatedAttribute($attribute, $file_contents, $config, $config_path);
            }
        }

        foreach ($deprecated_elements as $deprecated_element) {
            $deprecated_elements_xml = $dom_document->getElementsByTagNameNS(
                self::CONFIG_NAMESPACE,
                $deprecated_element,
            );
            if ($deprecated_elements_xml->length) {
                $deprecated_element_xml = $deprecated_elements_xml->item(0);
                self::processDeprecatedElement($deprecated_element_xml, $file_contents, $config, $config_path);
            }
        }
    }

    /**
     * The extensions a composer.json declares: those it requires (also for development), suggests, provides or
     * replaces, and those installed packages provide or replace (the polyfills). For the project, those of any
     * installed package; for a package of a monorepo, those of the packages it requires, directly or through the
     * packages they require.
     *
     * @param array<array-key, mixed> $composer_json
     * @param array<lowercase-string, array{
     *     require: list<lowercase-string>,
     *     extensions: array<string, true>,
     *     version: ?string,
     * }> $installed_packages
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getDeclaredExtensions(
        array $composer_json,
        array $installed_packages,
        bool $is_project,
    ): array {
        $extensions = [];
        $required = [];
        foreach (['require', 'require-dev', 'suggest', 'provide', 'replace'] as $key) {
            if (!isset($composer_json[$key]) || !is_array($composer_json[$key])) {
                continue;
            }

            foreach (array_keys($composer_json[$key]) as $name) {
                $name = strtolower((string) $name);
                if (str_starts_with($name, 'ext-')) {
                    $extensions[substr($name, 4)] = true;
                } elseif ($key === 'require' || $key === 'require-dev') {
                    $required[] = $name;
                }
            }
        }

        $reached = [];
        if ($is_project) {
            $reached = $installed_packages;
        } else {
            while ($required !== []) {
                $name = array_pop($required);
                if (isset($reached[$name]) || !isset($installed_packages[$name])) {
                    continue;
                }

                $reached[$name] = $installed_packages[$name];
                $required = [...$required, ...$installed_packages[$name]['require']];
            }
        }

        foreach ($reached as $package) {
            $extensions += $package['extensions'];
        }

        return $extensions;
    }

    /**
     * The packages installed in a project, from its installed.json, or else its composer.lock, by lowercase name,
     * and by the names of the packages they provide or replace: the packages they require, the extensions they
     * provide or replace, and their installed version if known.
     *
     * @return array<lowercase-string, array{
     *     require: list<lowercase-string>,
     *     extensions: array<string, true>,
     *     version: ?string,
     * }>
     */
    private static function readComposerPackages(string $base_dir, string $vendor_dir): array
    {
        $installed_path = $vendor_dir . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
        foreach ([$installed_path, Composer::getLockFilePath($base_dir)] as $path) {
            if (!is_file($path)) {
                continue;
            }

            $installed = json_decode((string) file_get_contents($path), true);
            if (!is_array($installed)) {
                continue;
            }

            $packages = [];
            if (isset($installed['packages']) && is_array($installed['packages'])) {
                $packages = $installed['packages'];
                if (isset($installed['packages-dev']) && is_array($installed['packages-dev'])) {
                    $packages = [...$packages, ...$installed['packages-dev']];
                }
            } elseif (array_is_list($installed)) {
                // the installed.json of Composer 1
                $packages = $installed;
            }

            $by_name = [];
            $by_alias = [];
            foreach (array_filter($packages, is_array(...)) as $package) {
                if (!isset($package['name']) || !is_string($package['name'])) {
                    continue;
                }

                $version = null;
                if (isset($package['version_normalized']) && is_string($package['version_normalized'])) {
                    $version = $package['version_normalized'];
                } elseif (isset($package['version']) && is_string($package['version'])) {
                    $version = $package['version'];
                }

                $require = [];
                if (isset($package['require']) && is_array($package['require'])) {
                    foreach (array_keys($package['require']) as $name) {
                        $require[] = strtolower((string) $name);
                    }
                }

                $extensions = [];
                $aliases = [];
                foreach (['provide', 'replace'] as $key) {
                    if (!isset($package[$key]) || !is_array($package[$key])) {
                        continue;
                    }

                    foreach (array_keys($package[$key]) as $name) {
                        $lower = strtolower((string) $name);
                        if (str_starts_with($lower, 'ext-')) {
                            $extensions[substr($lower, 4)] = true;
                        } else {
                            $aliases[$lower] = $package[$key][$name] === 'self.version' ? $version : null;
                        }
                    }
                }

                $by_name[strtolower($package['name'])] = [
                    'require' => $require,
                    'extensions' => $extensions,
                    'version' => $version,
                ];
                foreach ($aliases as $alias => $alias_version) {
                    $by_alias[$alias] ??= [
                        'require' => $require,
                        'extensions' => $extensions,
                        'version' => $alias_version,
                    ];
                }
            }

            return $by_name + $by_alias;
        }

        return [];
    }

    /**
     * The vendor-dir of a composer.json in $base_dir, or vendor
     *
     * @param array<array-key, mixed>|null $composer_json
     */
    private static function getVendorDir(?array $composer_json, string $base_dir): string
    {
        $vendor_dir = isset($composer_json['config']['vendor-dir'])
            && is_scalar($composer_json['config']['vendor-dir'])
                ? (string) $composer_json['config']['vendor-dir']
                : 'vendor';

        return Path::makeAbsolute($vendor_dir, $base_dir);
    }

    /**
     * @param non-empty-string $file_contents
     * @throws ConfigException
     */
    private static function fromXmlAndPaths(
        string $base_dir,
        string $file_contents,
        string $current_dir,
        ?string $config_path,
    ): self {
        $config = new static();

        $dom_document = self::loadDomDocument($base_dir, $file_contents);

        if (null !== $config_path) {
            // with what it includes through XInclude
            $config->hash = hash('xxh3', $dom_document->saveXML() . PSALM_VERSION);

            self::processConfigDeprecations(
                $config,
                $dom_document,
                $file_contents,
                $config_path,
            );
        }

        $config_xml = simplexml_import_dom($dom_document);
        assert($config_xml !== null);

        self::loadBooleanAttributes($config, $config_xml);

        $config->source_filename = $config_path;
        if ($config->resolve_from_config_file) {
            $config->base_dir = $base_dir;
        } else {
            $config->base_dir = $current_dir;
            $base_dir = $current_dir;
        }

        $composer_json = $config->readValidProjectComposerJson();
        self::loadExtensions($config, $config_xml, $composer_json);

        if (isset($config_xml['phpVersion'])) {
            $config->configured_php_version = (string) $config_xml['phpVersion'];
        }

        // the order matters: each step may read what the previous ones set
        self::loadAutoloader($config, $config_xml);
        self::loadCacheSettings($config, $config_xml, $base_dir);
        self::loadErrorLevelAndUnusedCode($config, $config_xml);
        self::loadScalarSettings($config, $config_xml);
        self::loadProjectFiles($config, $config_xml, $base_dir);
        self::loadTaintAnalysis($config, $config_xml, $base_dir);
        self::loadSymbols($config, $config_xml);
        self::loadStubs($config, $config_xml);
        self::loadPlugins($config, $config_xml, $composer_json);
        self::loadIssueHandlers($config, $config_xml, $base_dir);

        return $config;
    }

    private static function loadBooleanAttributes(self $config, SimpleXMLElement $config_xml): void
    {
        $booleanAttributes = [
            'arrayCache' => 'array_cache',
            'useDocblockTypes' => 'use_docblock_types',
            'useDocblockPropertyTypes' => 'use_docblock_property_types',
            'docblockPropertyTypesSealProperties' => 'docblock_property_types_seal_properties',
            'throwExceptionOnError' => 'throw_exception',
            'hideExternalErrors' => 'hide_external_errors',
            'hideAllErrorsExceptPassedFiles' => 'hide_all_errors_except_passed_files',
            'resolveFromConfigFile' => 'resolve_from_config_file',
            'allowFileIncludes' => 'allow_includes',
            'ignoreIncludeSideEffects' => 'ignore_include_side_effects',
            'respectIncludeOnce' => 'respect_include_once',
            'strictBinaryOperands' => 'strict_binary_operands',
            'allowBoolToLiteralBoolComparison' => 'allow_bool_to_literal_bool_comparison',
            'strictNullableComparison' => 'strict_nullable_comparison',
            'rememberPropertyAssignmentsAfterCall' => 'remember_property_assignments_after_call',
            'disableVarParsing' => 'disable_var_parsing',
            'allowStringToStandInForClass' => 'allow_string_standin_for_class',
            'disableSuppressAll' => 'disable_suppress_all',
            'usePhpDocMethodsWithoutMagicCall' => 'use_phpdoc_method_without_magic_or_parent',
            'usePhpDocPropertiesWithoutMagicCall' => 'use_phpdoc_property_without_magic_or_parent',
            'memoizeMethodCallResults' => 'memoize_method_calls',
            'hoistConstants' => 'hoist_constants',
            'addParamDefaultToDocblockType' => 'add_param_default_to_docblock_type',
            'checkForThrowsDocblock' => 'check_for_throws_docblock',
            'checkForThrowsInGlobalScope' => 'check_for_throws_in_global_scope',
            'ignoreInternalFunctionFalseReturn' => 'ignore_internal_falsable_issues',
            'ignoreInternalFunctionNullReturn' => 'ignore_internal_nullable_issues',
            'includePhpVersionsInErrorBaseline' => 'include_php_versions_in_error_baseline',
            'ensureArrayStringOffsetsExist' => 'ensure_array_string_offsets_exist',
            'ensureArrayIntOffsetsExist' => 'ensure_array_int_offsets_exist',
            'ensureStringOffsetsExist' => 'ensure_string_offsets_exist',
            'strictOptionalCallableParams' => 'strict_optional_callable_params',
            'ensureOverrideAttribute' => 'ensure_override_attribute',
            'suggestPurityAnnotations' => 'suggest_purity_annotations',
            'reportMissingIterableValueType' => 'report_missing_iterable_value_type',
            'assumeGettersMutationFree' => 'assume_getters_mutation_free',
            'reportMixedIssues' => 'show_mixed_issues',
            'skipChecksOnUnresolvableIncludes' => 'skip_checks_on_unresolvable_includes',
            'sealAllMethods' => 'seal_all_methods',
            'sealAllProperties' => 'seal_all_properties',
            'runTaintAnalysis' => 'run_taint_analysis',
            'usePhpStormMetaPath' => 'use_phpstorm_meta_path',
            'loadLibraryStubs' => 'load_library_stubs',
            'loadLibraryPlugins' => 'load_library_plugins',
            // a misspelling of the next one, which Psalm used to read instead of it
            'allowInternalNamedArgumentsCalls' => 'allow_internal_named_arg_calls',
            'allowInternalNamedArgumentCalls' => 'allow_internal_named_arg_calls',
            'allowNamedArgumentCalls' => 'allow_named_arg_calls',
            'findUnusedPsalmSuppress' => 'find_unused_psalm_suppress',
            'markAllNonInternalCodeAsApi' => 'mark_all_non_internal_code_as_api',
            'findUnusedBaselineEntry' => 'find_unused_baseline_entry',
            'allowAddBaselineEntries' => 'allow_add_baseline_entries',
            'findUnusedIssueHandlerSuppression' => 'find_unused_issue_handler_suppression',
            'reportInfo' => 'report_info',
            'restrictReturnTypes' => 'restrict_return_types',
            'limitMethodComplexity' => 'limit_method_complexity',
            'disallowLiteralKeysOnUnshapedArrays' => 'literal_array_key_check',
            'allFunctionsGlobal' => 'all_functions_global',
            'allConstantsGlobal' => 'all_constants_global',
            'forceJit' => 'force_jit',
            'inferPropertyTypesFromConstructor' => 'infer_property_types_from_constructor',
        ];

        foreach ($booleanAttributes as $xmlName => $internalName) {
            if (isset($config_xml[$xmlName])) {
                $config->{$internalName} = self::isTrue($config_xml[$xmlName]);
            }
        }
    }

    private static function isTrue(?SimpleXMLElement $attribute): bool
    {
        return in_array((string) $attribute, ['true', '1'], true);
    }

    /**
     * @param array<array-key, mixed>|null $composer_json
     * @psalm-suppress MixedAssignment
     */
    private static function loadExtensions(
        self $config,
        SimpleXMLElement $config_xml,
        ?array $composer_json,
    ): void {
        $requirements = $composer_json['require'] ?? null;
        foreach (is_array($requirements) ? $requirements : [] as $required => $_) {
            if (str_starts_with((string) $required, "ext-")) {
                $required_ext = strtolower(substr((string) $required, 4));
                if (array_key_exists($required_ext, $config->php_extensions)) {
                    $config->php_extensions[$required_ext] = true;
                } else {
                    $config->php_extensions_not_supported[$required_ext] = true;
                }
            }
        }

        if ($composer_json !== null) {
            $config->installed_composer_packages = self::readComposerPackages(
                $config->getProjectRoot(),
                $config->getProjectVendorDir(),
            );
            $config->declared_extensions = self::getDeclaredExtensions(
                $composer_json,
                $config->installed_composer_packages,
                true,
            );
            try {
                $config->lowest_composer_php_version_id = self::getLowestPhpVersionId($composer_json);
            } catch (UnexpectedValueException $e) {
                throw new UnexpectedValueException(
                    'Invalid composer.json at ' . Composer::getJsonFilePath($config->getProjectRoot())
                    . ': ' . $e->getMessage(),
                    0,
                    $e,
                );
            }
        }

        if (isset($config_xml->enableExtensions) && isset($config_xml->enableExtensions->extension)) {
            foreach ($config_xml->enableExtensions->extension as $extension) {
                assert(isset($extension["name"]));
                $extensionName = (string) $extension["name"];
                assert(array_key_exists($extensionName, $config->php_extensions));
                $config->php_extensions[$extensionName] = true;
                $config->enabled_extensions[strtolower($extensionName)] = true;
                if ($config->declared_extensions !== null) {
                    $config->declared_extensions[strtolower($extensionName)] = true;
                }
            }
        }
    }

    /**
     * @throws ConfigException
     */
    private static function loadAutoloader(self $config, SimpleXMLElement $config_xml): void
    {
        if (isset($config_xml['autoloader'])) {
            $autoloader = (string) $config_xml['autoloader'];
            $autoloader_path = $config->base_dir . DIRECTORY_SEPARATOR . $autoloader;

            if (!file_exists($autoloader_path)) {
                // in here for legacy reasons where people put absolute paths but psalm resolved it relative
                if (Path::isAbsolute($autoloader)) {
                    $autoloader_path = $autoloader;
                }

                if (!file_exists($autoloader_path)) {
                    throw new ConfigException('Cannot locate autoloader');
                }
            }

            $config->autoloader = (string) realpath($autoloader_path);
        }
    }

    private static function loadCacheSettings(self $config, SimpleXMLElement $config_xml, string $base_dir): void
    {
        if (self::isTrue($config_xml['noCache'])) {
            $config->cache_directory = null;
        } elseif (isset($config_xml['cacheDirectory'])) {
            $config->cache_directory = (string)$config_xml['cacheDirectory'];
        } else {
            $config->cache_directory = self::getDefaultCacheDirectory();
        }

        $config->global_cache_directory = $config->cache_directory;

        if ($config->global_cache_directory !== null) {
            $searched_cache_directory = realpath(Path::makeAbsolute($config->global_cache_directory, $base_dir));

            if ($searched_cache_directory !== false) {
                $config->searched_cache_directory = $searched_cache_directory . DIRECTORY_SEPARATOR;
            }
        }

        if ($config->cache_directory !== null) {
            $config->cache_directory .= DIRECTORY_SEPARATOR . hash('xxh3', $base_dir);
        }

        if (isset($config_xml['serializer'])) {
            $attribute_text = (string) $config_xml['serializer'];
            $config->use_igbinary = $attribute_text === 'igbinary';
            if ($config->use_igbinary
                && (
                    !function_exists('igbinary_serialize')
                    || !function_exists('igbinary_unserialize')
                )
            ) {
                $config->use_igbinary = false;
                $config->config_warnings[] = 'ext-igbinary is missing, using the PHP serializer'
                    . ' (serializer="igbinary" in the config)';
            }
        } elseif ($igbinary_version = phpversion('igbinary')) {
            $config->use_igbinary = version_compare($igbinary_version, '2.0.5') >= 0;
        }

        $config->compressor = self::resolveCompressor(
            (string) ($config_xml['compressor'] ?? 'auto'),
            $config->config_warnings,
        );
    }

    /**
     * @throws ConfigException
     */
    private static function loadErrorLevelAndUnusedCode(self $config, SimpleXMLElement $config_xml): void
    {
        if (isset($config_xml['findUnusedCode'])) {
            $config->find_unused_code = self::isTrue($config_xml['findUnusedCode']);
        }

        $config->find_unused_variables = isset($config_xml['findUnusedVariablesAndParams'])
            ? self::isTrue($config_xml['findUnusedVariablesAndParams'])
            : $config->find_unused_code;

        if (isset($config_xml['errorLevel'])) {
            $attribute_text = (int) $config_xml['errorLevel'];

            if (!in_array($attribute_text, [1, 2, 3, 4, 5, 6, 7, 8], true)) {
                throw new ConfigException(
                    'Invalid error level ' . $config_xml['errorLevel'],
                );
            }

            $config->level = $attribute_text;
        } else {
            $config->level = 2;
        }
    }

    private static function loadScalarSettings(self $config, SimpleXMLElement $config_xml): void
    {
        if (isset($config_xml['errorBaseline'])) {
            $attribute_text = (string) $config_xml['errorBaseline'];
            $config->error_baseline = $attribute_text;
        }

        if (isset($config_xml['maxStringLength'])) {
            $attribute_text = (int)$config_xml['maxStringLength'];
            $config->max_string_length = $attribute_text;
        }

        if (isset($config_xml['maxShapedArraySize'])) {
            $attribute_text = (int)$config_xml['maxShapedArraySize'];
            $config->max_shaped_array_size = $attribute_text;
        }

        if (isset($config_xml['maxDisjointShapes'])) {
            $attribute_text = (int)$config_xml['maxDisjointShapes'];
            $config->max_disjoint_shapes = $attribute_text;
        }

        if (isset($config_xml['longScanWarning'])) {
            $attribute_text = (float)$config_xml['longScanWarning'];
            $config->long_scan_warning = $attribute_text;
        }

        if (isset($config_xml['minTypeCoverage'])) {
            $config->min_type_coverage = (float) $config_xml['minTypeCoverage'];
        }

        if (isset($config_xml['triggerErrorExits'])) {
            $attribute_text = (string) $config_xml['triggerErrorExits'];
            if ($attribute_text === 'always' || $attribute_text === 'never') {
                $config->trigger_error_exits = $attribute_text;
            }
        }

        if (isset($config_xml['threads'])) {
            [$config->threads, $config->relative_threads]
                = self::parseThreads((string) $config_xml['threads'], 'threads');
            $config->scan_threads = $config->threads;
            $config->relative_scan_threads = $config->relative_threads;
        }

        if (isset($config_xml['scanThreads'])) {
            [$config->scan_threads, $config->relative_scan_threads]
                = self::parseThreads((string) $config_xml['scanThreads'], 'scanThreads');
        }
    }

    /**
     * @throws ConfigException
     */
    private static function loadProjectFiles(self $config, SimpleXMLElement $config_xml, string $base_dir): void
    {
        if (isset($config_xml->projectFiles)) {
            $config->project_files = self::loadProjectFileFilter(
                '<projectFiles>',
                $config_xml->projectFiles,
                $base_dir,
            );
        }

        // any paths passed via CLI should be added to the projectFiles
        // as they're getting analyzed like if they are part of the project
        // ProjectAnalyzer::getInstance()->check_paths_files is not populated at this point in time

        $paths_to_check = null;

        global $argv;

        // Only the CLI entry points read the arguments of the process: a host that loads a config as a library
        // (PHPUnit, ParaTest, a Symfony console) has arguments of its own, and CliUtils exits on one it can't resolve.
        // Hack for Symfonys own argv resolution.
        // @see https://github.com/vimeo/psalm/issues/10465
        if (self::$add_command_line_paths && basename($argv[0] ?? '') !== 'psalm-plugin') {
            // reading STDIN here would consume it before Psalm restarts, so the paths of `psalm -` are left out
            $paths_to_check = CliUtils::getPathsToCheck(null, false);
        }

        if ($paths_to_check !== null) {
            $paths_to_add_to_project_files = [];
            foreach ($paths_to_check as $path) {
                // if we have an .xml arg here, the files passed are invalid
                // valid cases (in which we don't want to add CLI passed files to projectFiles though)
                // are e.g. if running phpunit tests for psalm itself
                if (str_ends_with($path, '.xml')) {
                    $paths_to_add_to_project_files = [];
                    break;
                }

                if (!$config->isInProjectDirs($path)) {
                    $paths_to_add_to_project_files[] = $path;
                }
            }

            if ($paths_to_add_to_project_files !== []) {
                $project_files_xml = $config_xml->projectFiles ?? $config_xml->addChild('projectFiles');
                assert($project_files_xml !== null);

                foreach ($paths_to_add_to_project_files as $path) {
                    if (is_dir($path)) {
                        $child = $project_files_xml->addChild('directory');
                    } else {
                        $child = $project_files_xml->addChild('file');
                    }

                    $child->addAttribute('name', $path);
                }

                $config->project_files = self::loadProjectFileFilter(
                    '<projectFiles>',
                    $project_files_xml,
                    $base_dir,
                );
            }
        }

        if (isset($config_xml->extraFiles)) {
            $config->extra_files = self::loadProjectFileFilter('<extraFiles>', $config_xml->extraFiles, $base_dir);
        }
    }

    /**
     * @throws ConfigException
     */
    private static function loadTaintAnalysis(self $config, SimpleXMLElement $config_xml, string $base_dir): void
    {
        if (isset($config_xml->taintAnalysis->ignoreFiles)) {
            $taint_ignore_files_xml = $config_xml->taintAnalysis->ignoreFiles;
            $config->taint_analysis_ignored_files = self::loadWithContext(
                '<taintAnalysis><ignoreFiles>',
                static fn(): TaintAnalysisFileFilter => TaintAnalysisFileFilter::loadFromXMLElement(
                    $taint_ignore_files_xml,
                    $base_dir,
                    false,
                ),
            );
        }

        if (isset($config_xml->taintAnalysis->taints->taint)) {
            $config->loadCustomTaints($config_xml->taintAnalysis->taints->taint);
        }
    }

    /**
     * The file extensions, classes, functions, constants and variables the config names
     *
     * @throws ConfigException
     */
    private static function loadSymbols(self $config, SimpleXMLElement $config_xml): void
    {
        if (isset($config_xml->fileExtensions->extension)) {
            $config->file_extensions = [];

            $config->loadFileExtensions($config_xml->fileExtensions->extension);
        }

        if (isset($config_xml->mockClasses) && isset($config_xml->mockClasses->class)) {
            foreach ($config_xml->mockClasses->class as $mock_class) {
                $config->mock_classes[] = strtolower(ltrim((string) $mock_class['name'], '\\'));
            }
        }

        if (isset($config_xml->universalObjectCrates) && isset($config_xml->universalObjectCrates->class)) {
            foreach ($config_xml->universalObjectCrates->class as $universal_object_crate) {
                $classString = (string) $universal_object_crate['name'];
                $config->addUniversalObjectCrate($classString);
            }
        }

        if (isset($config_xml->classesComparedByValue->class)) {
            foreach ($config_xml->classesComparedByValue->class as $class_compared_by_value) {
                $config->addClassComparedByValue((string) $class_compared_by_value['name']);
            }
        }

        if (isset($config_xml->ignoreExceptions)) {
            if (isset($config_xml->ignoreExceptions->class)) {
                foreach ($config_xml->ignoreExceptions->class as $exception_class) {
                    $exception_name = ltrim((string) $exception_class['name'], '\\');
                    if (!self::isTrue($exception_class['onlyGlobalScope'])) {
                        $config->ignored_exceptions[$exception_name] = true;
                    }
                    $config->ignored_exceptions_in_global_scope[$exception_name] = true;
                }
            }
            if (isset($config_xml->ignoreExceptions->classAndDescendants)) {
                foreach ($config_xml->ignoreExceptions->classAndDescendants as $exception_class) {
                    $exception_name = ltrim((string) $exception_class['name'], '\\');
                    if (!self::isTrue($exception_class['onlyGlobalScope'])) {
                        $config->ignored_exceptions_and_descendants[$exception_name] = true;
                    }
                    $config->ignored_exceptions_and_descendants_in_global_scope[$exception_name] = true;
                }
            }
        }

        if (isset($config_xml->unsuppressibleIssues) && isset($config_xml->unsuppressibleIssues->issue)) {
            foreach ($config_xml->unsuppressibleIssues->issue as $unsuppressible_issue) {
                $config->addUnsuppressibleIssue(
                    (string) $unsuppressible_issue['name'],
                    self::isTrue($unsuppressible_issue['allowSuppressions']),
                    self::isTrue($unsuppressible_issue['allowBaseline']),
                );
            }
        }

        if (isset($config_xml->forbiddenFunctions) && isset($config_xml->forbiddenFunctions->function)) {
            foreach ($config_xml->forbiddenFunctions->function as $forbidden_function) {
                $forbidden_name = strtolower(ltrim((string) $forbidden_function['name'], '\\'));
                $config->forbidden_functions[$forbidden_name] = true;

                if (isset($forbidden_function['message'])) {
                    $config->forbidden_function_messages[$forbidden_name] = (string) $forbidden_function['message'];
                }
            }
        }

        if (isset($config_xml->forbiddenConstants) && isset($config_xml->forbiddenConstants->constant)) {
            foreach ($config_xml->forbiddenConstants->constant as $forbidden_constant) {
                $config->forbidden_constants[ltrim((string) $forbidden_constant['name'], '\\')] = true;
            }
        }

        if (isset($config_xml->globals) && isset($config_xml->globals->var)) {
            foreach ($config_xml->globals->var as $var) {
                $config->globals['$' . (string) $var['name']] = (string) $var['type'];
            }
        }
    }

    /**
     * @throws ConfigException
     */
    private static function loadStubs(self $config, SimpleXMLElement $config_xml): void
    {
        if (isset($config_xml->stubs)) {
            // the files and directories are registered in the order they are listed, as a stub may need another
            foreach ($config_xml->stubs->children() ?? [] as $stub) {
                if ($stub->getName() === 'file') {
                    $stub_file_name = (string)$stub['name'];
                    if (!Path::isAbsolute($stub_file_name)) {
                        $stub_file_name = $config->base_dir . DIRECTORY_SEPARATOR . $stub_file_name;
                    }
                    $file_path = realpath($stub_file_name);

                    if (!$file_path) {
                        throw new ConfigException('Cannot resolve stubfile path ' . $stub_file_name);
                    }

                    $config->addStubFileFromXml($file_path, $stub);
                } elseif ($stub->getName() === 'directory') {
                    $stub_directory_name = (string)$stub['name'];
                    if (!Path::isAbsolute($stub_directory_name)) {
                        $stub_directory_name = $config->base_dir . DIRECTORY_SEPARATOR . $stub_directory_name;
                    }
                    $directory_path = realpath($stub_directory_name);

                    if ($directory_path === false || !is_dir($directory_path)) {
                        throw new ConfigException('Cannot resolve stubs directory path ' . $stub_directory_name);
                    }

                    $stub_file_paths = [];
                    foreach (new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($directory_path, FilesystemIterator::SKIP_DOTS),
                    ) as $file) {
                        assert($file instanceof SplFileInfo);
                        if (in_array($file->getExtension(), ['php', 'phpstub'], true)) {
                            $stub_file_paths[] = $file->getPathname();
                        }
                    }

                    // a stub may use the classes of another one, so keep the order the same on every machine
                    sort($stub_file_paths);

                    foreach ($stub_file_paths as $file_path) {
                        $config->addStubFileFromXml($file_path, $stub);
                    }
                }
            }
        }
    }

    /**
     * The plugins the config lists, then those the libraries of the project enable (see loadLibraryPlugins)
     *
     * @param array<array-key, mixed>|null $composer_json
     * @psalm-suppress MixedAssignment
     */
    private static function loadPlugins(self $config, SimpleXMLElement $config_xml, ?array $composer_json): void
    {
        // this plugin loading system borrows heavily from etsy/phan
        if (isset($config_xml->plugins)) {
            if (isset($config_xml->plugins->plugin)) {
                foreach ($config_xml->plugins->plugin as $plugin) {
                    $plugin_file_name = (string) $plugin['filename'];

                    $path = Path::isAbsolute($plugin_file_name)
                        ? $plugin_file_name
                        : $config->base_dir . DIRECTORY_SEPARATOR . $plugin_file_name;

                    $config->addPluginPath($path);
                }
            }
            if (isset($config_xml->plugins->pluginClass)) {
                foreach ($config_xml->plugins->pluginClass as $plugin) {
                    $plugin_class_name = $plugin['class'];
                    // any child elements are used as plugin configuration
                    $plugin_config = null;
                    if ($plugin->count()) {
                        $plugin_config = $plugin->children();
                    }

                    $config->addPluginClass((string) $plugin_class_name, $plugin_config);
                }
            }
        }

        if ($config->load_library_plugins) {
            $library_plugin_classes = [];
            foreach (self::readInstalledPackages($config->getProjectInstalledJsonPath()) as $package) {
                if ($package['plugin_class'] !== null
                    && in_array($package['name'], self::LIBRARY_PLUGIN_PACKAGES, true)
                ) {
                    $library_plugin_classes[] = $package['plugin_class'];
                }
            }

            foreach (['require', 'require-dev'] as $section) {
                $requirements = $composer_json[$section] ?? null;
                foreach (is_array($requirements) ? $requirements : [] as $package => $_) {
                    $plugin_class_name = self::getFirstPartyPluginClass(strtolower((string) $package));
                    if ($plugin_class_name !== null) {
                        $library_plugin_classes[] = $plugin_class_name;
                    }
                }
            }

            foreach ($library_plugin_classes as $plugin_class_name) {
                if (!array_any(
                    $config->plugin_classes,
                    static fn(array $plugin): bool =>
                        strtolower(ltrim($plugin['class'], '\\')) === strtolower($plugin_class_name),
                )) {
                    $config->addPluginClass($plugin_class_name);
                }
            }
        }
    }

    /**
     * @throws ConfigException
     */
    private static function loadIssueHandlers(self $config, SimpleXMLElement $config_xml, string $base_dir): void
    {
        if (isset($config_xml->issueHandlers)) {
            foreach ($config_xml->issueHandlers as $issue_handlers) {
                $issue_handler_children = $issue_handlers->children();
                if ($issue_handler_children) {
                    foreach ($issue_handler_children as $key => $issue_handler) {
                        $handled_issue = $key === 'PluginIssue' ? (string) $issue_handler['name'] : $key;

                        $loaded_handler = self::loadWithContext(
                            $key === 'PluginIssue' ? '<PluginIssue name="' . $handled_issue . '">' : '<' . $key . '>',
                            static fn(): IssueHandler => IssueHandler::loadFromXMLElement($issue_handler, $base_dir),
                        );

                        // an issue named twice keeps what both elements say
                        if (isset($config->issue_handlers[$handled_issue])) {
                            $config->issue_handlers[$handled_issue]->mergeLater(
                                $loaded_handler,
                                isset($issue_handler['errorLevel']),
                            );
                        } else {
                            $config->issue_handlers[$handled_issue] = $loaded_handler;
                        }
                    }
                }
            }
        }
    }

    /**
     * @return array{?int<1, max>, ?non-empty-string} a number of threads, or a `-N` or `N%` setting; neither for `auto`
     * @psalm-pure
     */
    private static function parseThreads(string $value, string $attribute): array
    {
        $threads = ThreadCount::parse($value);

        if ($threads === null) {
            throw new ConfigException($attribute . ' must be ' . ThreadCount::VALUES . ', got "' . $value . '"');
        }

        if (is_int($threads)) {
            return [$threads, null];
        }

        return [null, $threads === 'auto' ? null : $threads];
    }

    /**
     * The first-party plugin of a library composer.json requires (see loadLibraryPlugins): that of any Symfony
     * package but the polyfills, which libraries require without using Symfony
     *
     * @psalm-pure
     */
    private static function getFirstPartyPluginClass(string $package): ?string
    {
        if (str_starts_with($package, 'symfony/') && !str_starts_with($package, 'symfony/polyfill-')) {
            return 'Psalm\SymfonyPsalmPlugin\Plugin';
        }

        return self::FIRST_PARTY_PLUGINS[$package] ?? null;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getInstance(): Config
    {
        if (self::$instance) {
            return self::$instance;
        }

        throw new UnexpectedValueException('No config initialized');
    }

    /**
     * @param list<ClassLoader> $autoloaders
     * @psalm-external-mutation-free
     */
    public function setComposerClassLoader(array $autoloaders): void
    {
        $this->autoloaders = $autoloaders;
    }

    /**
     * The CLI entry points set this while they load the config
     *
     * @psalm-capabilities write-globals
     */
    public static function setAddCommandLinePaths(bool $add): void
    {
        self::$add_command_line_paths = $add;
    }

    /** @return array<string, IssueHandler> */
    public function getIssueHandlers(): array
    {
        return $this->issue_handlers;
    }

    public function setAdvancedErrorLevel(string $issue_key, array $config, ?string $default_error_level = null): void
    {
        $this->issue_handlers[$issue_key] = new IssueHandler();
        if ($default_error_level !== null) {
            $this->issue_handlers[$issue_key]->setErrorLevel($default_error_level);
        }
        $this->issue_handlers[$issue_key]->setCustomLevels($config, $this->base_dir);
    }

    public function safeSetAdvancedErrorLevel(
        string $issue_key,
        array $config,
        ?string $default_error_level = null,
    ): void {
        if (!isset($this->issue_handlers[$issue_key])) {
            $this->setAdvancedErrorLevel($issue_key, $config, $default_error_level);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function setCustomErrorLevel(string $issue_key, string $error_level): void
    {
        $this->issue_handlers[$issue_key] = new IssueHandler();
        $this->issue_handlers[$issue_key]->setErrorLevel($error_level);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function safeSetCustomErrorLevel(string $issue_key, string $error_level): void
    {
        if (!isset($this->issue_handlers[$issue_key])) {
            $this->setCustomErrorLevel($issue_key, $error_level);
        }
    }

    /**
     * @throws ConfigException if a taint's name isn't one, is a built-in taint's (but for a declaration of pii or log
     *  alone, which only gives a warning) or is declared twice, or if an alias isn't one of those of the built-in
     *  taints
     */
    private function loadCustomTaints(SimpleXMLElement $taints): void
    {
        // the aliases of built-in taints: the names of more than one kind
        $aliases = [];
        foreach (TaintKind::TAINT_NAMES as $name => $kinds) {
            if (($kinds & ($kinds - 1)) !== 0) {
                $aliases[$name] = true;
            }
        }

        foreach ($taints as $taint) {
            $name = (string) $taint['name'];
            // a word, like the taints of the annotations, which can't start like a conditional taint or a complement
            if (preg_match('/^[A-Za-z_][\w-]*$/', $name) !== 1) {
                throw new ConfigException('Invalid custom taint name "' . $name . '"');
            }

            if (isset(TaintKind::TAINT_NAMES[$name])) {
                // a declaration from before these taints were built-in, which only named it
                if (!isset($taint->alias) && ($name === 'pii' || $name === 'log')) {
                    $this->config_warnings[] = 'The taint "' . $name . '" is built-in: remove its declaration from'
                        . ' <taintAnalysis><taints> in the config';

                    continue;
                }

                throw new ConfigException('The custom taint "' . $name . '" has the name of a built-in taint');
            }

            // `@psalm-taint-sink none $param`: a parameter without sinks
            if ($name === 'none') {
                throw new ConfigException('A custom taint can\'t be named "none", which means no taint');
            }

            if (isset($this->custom_taints[$name])) {
                throw new ConfigException('The custom taint "' . $name . '" is declared twice');
            }

            $this->custom_taints[$name] = [];
            if (!isset($taint->alias)) {
                continue;
            }

            foreach ($taint->alias as $alias) {
                $alias_name = (string) $alias['name'];
                if (!isset($aliases[$alias_name])) {
                    throw new ConfigException(
                        'The custom taint "' . $name . '" can only be added to an alias of built-in taints ('
                        . implode(', ', array_keys($aliases)) . '), not to "' . $alias_name . '"',
                    );
                }

                $this->custom_taints[$name][] = $alias_name;
            }
        }
    }

    /**
     * @throws ConfigException if a Config file could not be found
     */
    private function loadFileExtensions(SimpleXMLElement $extensions): void
    {
        foreach ($extensions as $extension) {
            $extension_name = (string) preg_replace('/^\.?/', '', (string) $extension['name'], 1);
            $this->file_extensions[] = $extension_name;

            if (isset($extension['scanner'])) {
                $path = $this->base_dir . DIRECTORY_SEPARATOR . (string) $extension['scanner'];

                if (!file_exists($path)) {
                    throw new ConfigException('Error parsing config: cannot find file ' . $path);
                }

                $this->filetype_scanner_paths[$extension_name] = $path;
            }

            if (isset($extension['checker'])) {
                $path = $this->base_dir . DIRECTORY_SEPARATOR . (string) $extension['checker'];

                if (!file_exists($path)) {
                    throw new ConfigException('Error parsing config: cannot find file ' . $path);
                }

                $this->filetype_analyzer_paths[$extension_name] = $path;
            }
        }
    }

    public function addPluginPath(string $path): void
    {
        if (!file_exists($path)) {
            throw new InvalidArgumentException('Cannot find plugin file ' . $path);
        }

        $this->plugin_paths[] = $path;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addPluginClass(string $class_name, ?SimpleXMLElement $plugin_config = null): void
    {
        $this->plugin_classes[] = ['class' => $class_name, 'config' => $plugin_config];
    }

    /** @return array<array{class:string, config:?SimpleXMLElement}> */
    public function getPluginClasses(): array
    {
        return $this->plugin_classes;
    }

    /**
     * The real path of the file that defines each loaded plugin class, by its name in the config
     *
     * @internal
     * @return array<string, string>
     */
    public function getPluginFiles(): array
    {
        return array_map(self::getFileOfPlugin(...), $this->plugins);
    }

    /**
     * The real path of the file that defines the class of each loaded plugin file, by the path the file was given as
     *
     * @internal
     * @return array<string, string>
     */
    public function getFilePlugins(): array
    {
        return array_map(self::getFileOfPlugin(...), $this->file_plugin_classes);
    }

    /**
     * What PHP loaded, not what a new lookup finds: the autoloaders, the include_path and the working directory may
     * have changed, and require_once searches the include_path for a relative path
     *
     * @param PluginInterface|class-string $plugin
     */
    private static function getFileOfPlugin(PluginInterface|string $plugin): string
    {
        $file = (new ReflectionClass($plugin))->getFileName();
        assert($file !== false, 'No PHP extension defines a plugin');

        return self::resolvePath($file);
    }

    /**
     * What keys the storage caches on the plugins, known before they are loaded:
     * - each plugin file, custom file scanner and checker, and the files under its directory when that directory is
     *   inside the project, where the code it requires usually is;
     * - for each plugin class, the files under the directory of its file, where its hooks usually are, and the
     *   installed.json of the Composer vendor directory that provides it, which changes when Composer installs or
     *   updates a package there.
     *
     * Each file counts by its contents, not its mtime: a CI job that runs composer install gets a new installed.json,
     * and a fresh checkout new project files, with the same contents.
     *
     * @internal
     * @return list<string>
     */
    public function getPluginCacheDependencies(): array
    {
        $dependencies = [];
        $base_dir = realpath($this->base_dir);
        if ($base_dir === false) {
            $base_dir = $this->base_dir;
        }

        // every run changes the cache, which may be below the directory of a plugin
        $cache_directory = $this->global_cache_directory === null
            ? false
            : realpath(Path::makeAbsolute($this->global_cache_directory, $base_dir));

        $plugin_entries = [];
        foreach ([$this->plugin_paths, $this->filetype_scanner_paths, $this->filetype_analyzer_paths] as $paths) {
            foreach ($paths as $path) {
                $plugin_entries[] = [$path, false];
            }
        }

        foreach ($this->plugin_classes as $plugin_entry) {
            $class = ltrim($plugin_entry['class'], '\\');
            // the autoloaders loadPlugin() tries, in the same order
            $file = $this->getComposerFilePathForClassLike($class);
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                if ($file !== false) {
                    break;
                }
                $file = $loader->findFile($class);
            }

            // a class that no Composer autoloader maps may still be loaded, or be autoloadable by another one
            if ($file === false && self::pluginClassExists($class)) {
                $file = (new ReflectionClass($class))->getFileName();
            }

            $dependencies[] = $class;
            if ($file !== false) {
                $plugin_entries[] = [$file, true];
            }
        }

        foreach ($plugin_entries as [$file, $is_class]) {
            // the paths of Composer's autoloader go through vendor/composer/../.., and a directory can have a short
            // name on Windows
            $real_file = realpath($file);
            if ($real_file !== false) {
                $file = $real_file;
            }

            $plugin_files = [$file];
            // with a plugin among the files of the project, or at its root, every change to the project, or to
            // the cache, would be a change to the plugin. A plugin file can be anywhere, so only one inside the
            // project brings its directory.
            $directory = dirname($file);
            if (!$this->isInProjectDirs($file)
                && !Path::isBasePath($directory, $base_dir)
                && ($is_class || Path::isBasePath($base_dir, $directory))
            ) {
                $plugin_files = [];
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                    RecursiveIteratorIterator::CATCH_GET_CHILD,
                );
                $iterator->rewind();

                while ($iterator->valid()) {
                    $path = $iterator->getPathname();
                    if ($iterator->isFile()
                        && ($cache_directory === false
                            || !str_starts_with($path, $cache_directory . DIRECTORY_SEPARATOR))
                    ) {
                        $plugin_files[] = $path;
                    }

                    $iterator->next();
                }
                sort($plugin_files);
            }

            foreach ($plugin_files as $plugin_file) {
                $dependencies[] = $plugin_file . "\0" . (string) @hash_file('xxh128', $plugin_file);
            }

            if (!$is_class) {
                continue;
            }

            for ($dir = dirname($file); dirname($dir) !== $dir; $dir = dirname($dir)) {
                $installed = $dir . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
                if (is_file($installed)) {
                    $dependencies[] = $installed . "\0" . (string) @hash_file('xxh128', $installed);
                    break;
                }
            }
        }

        return $dependencies;
    }

    /**
     * The files the plugins say they read, asked once
     *
     * @internal
     * @throws ConfigException if a plugin cannot be loaded or fails to answer
     */
    public function getPluginFileReads(): PluginFileReadSet
    {
        return $this->plugin_file_reads ??= new PluginFileReadSet($this->base_dir, $this->askPluginFileReads());
    }

    /**
     * Whether a process that starts now would get another answer, or other contents, than this one had when it first
     * asked for the contents
     *
     * @internal
     * @throws ConfigException if a plugin fails to answer
     */
    public function arePluginFileReadsOutdated(): bool
    {
        return $this->getPluginFileReads()->isOutdated($this->askPluginFileReads());
    }

    /**
     * @return list<array{string, ?PluginFileReads}>
     * @throws ConfigException if a plugin cannot be loaded or fails to answer
     */
    private function askPluginFileReads(): array
    {
        $names = $this->getPluginNamesByKey();
        $declarations = [];
        foreach ($this->plugin_classes as ['class' => $class, 'config' => $plugin_config]) {
            $plugin = $this->loadPlugin(null, $class);
            $reads = null;
            if ($plugin instanceof PluginFileReadsInterface) {
                try {
                    $reads = ErrorHandler::runProjectCode(
                        'getting the file reads of the plugin ' . $class,
                        static fn(): PluginFileReads => $plugin->getFileReads($plugin_config),
                    );
                } catch (Throwable $t) {
                    throw new ConfigException('Failed to get the file reads of plugin ' . $class, 1_635_800_584, $t);
                }
            }

            $declarations[] = [$names['class:' . strtolower(ltrim($class, '\\'))], $reads];
        }

        foreach ($this->plugin_paths as $path) {
            $declarations[] = [$names['file:' . self::resolvePath($path)], null];
        }

        return $declarations;
    }

    /**
     * The names the startup output shows for the enabled plugins:
     * - `psalm/phpunit` for a class a Composer package declares (see stripPluginAffixes());
     * - `MyPlugin` for any other class, `Acme\Foo\Plugin` when its short name is `Plugin`;
     * - `plugins/a.php` for a file, relative to the base dir when inside it, as given otherwise.
     *
     * @internal
     * @return list<string>
     */
    public function getPluginNames(): array
    {
        return array_values($this->getPluginNamesByKey());
    }

    /**
     * @return array<string, string> `class:` and the lowercase class, or `file:` and the resolved path => the name
     */
    private function getPluginNamesByKey(): array
    {
        $package_by_class = [];
        if ($this->plugin_classes !== []) {
            $installed_paths = [];
            foreach ([self::getPsalmInstalledJsonPath(), $this->getProjectInstalledJsonPath()] as $installed_path) {
                $installed_paths[self::resolvePath($installed_path)] = $installed_path;
            }

            // the packages of the project win over the ones of Psalm's own installation
            foreach ($installed_paths as $installed_path) {
                foreach (self::readInstalledPackages($installed_path) as $package) {
                    if ($package['plugin_class'] !== null) {
                        $package_by_class[strtolower(ltrim($package['plugin_class'], '\\'))] = $package['name'];
                    }
                }
            }
        }

        // a plugin is one class or one file, whatever it is called: the first spelling is shown
        $names = [];
        foreach ($this->plugin_classes as $plugin_entry) {
            $class = ltrim($plugin_entry['class'], '\\');
            $key = 'class:' . strtolower($class);
            $package = $package_by_class[strtolower($class)] ?? null;
            if ($package !== null) {
                $names[$key] ??= self::stripPluginAffixes($package);
                continue;
            }

            $short_name = self::getShortName($class);
            $names[$key] ??= strcasecmp($short_name, 'Plugin') === 0 ? $class : $short_name;
        }

        foreach ($this->plugin_paths as $path) {
            $names['file:' . self::resolvePath($path)] ??= Path::isAbsolute($path)
                ? $this->shortenFileName($path)
                : $path;
        }

        return $names;
    }

    /**
     * The package name without the plugin/psalm affixes of its name, repeated ones included
     * (`weirdan/doctrine-psalm-plugin` is `weirdan/doctrine`); the full name when nothing but an affix would remain
     * (`foo/psalm-plugin`)
     *
     * @psalm-pure
     */
    private static function stripPluginAffixes(string $package_name): string
    {
        [$vendor, $name] = explode('/', $package_name, 2) + [1 => ''];
        $name = (string) preg_replace('/^(?:(?:plugin|psalm)-)+|(?:-(?:plugin|psalm))+$/', '', $name);

        return in_array($name, ['', 'plugin', 'psalm'], true) ? $package_name : $vendor . '/' . $name;
    }

    public function processPluginFileExtensions(ProjectAnalyzer $projectAnalyzer): void
    {
        // a run without caches has not asked yet
        $this->getPluginFileReads();

        $projectAnalyzer->progress->debug('Process plugin adjustments...' . PHP_EOL);
        $socket = new PluginFileExtensionsSocket($this);
        foreach ($this->plugin_classes as $pluginClassEntry) {
            $pluginClassName = $pluginClassEntry['class'];
            $pluginConfig = $pluginClassEntry['config'];
            $plugin = $this->loadPlugin($projectAnalyzer, $pluginClassName);
            $projectAnalyzer->progress->debug('Loaded plugin ' . $pluginClassName . PHP_EOL);
            if (!$plugin instanceof PluginFileExtensionsInterface) {
                continue;
            }
            try {
                $plugin->processFileExtensions($socket, $pluginConfig);
            } catch (Throwable $t) {
                throw new ConfigException(
                    'Failed to process plugin file extensions ' . $pluginClassName,
                    1_635_800_581,
                    $t,
                );
            }
            $projectAnalyzer->progress->debug('Initialized plugin ' . $pluginClassName . ' successfully' . PHP_EOL);
        }
        // populate additional aspects after plugins have been initialized
        foreach ($socket->getAdditionalFileExtensions() as $fileExtension) {
            $this->file_extensions[] = $fileExtension;
        }
        foreach ($socket->getAdditionalFileTypeScanners() as $extension => $className) {
            $this->filetype_scanners[$extension] = $className;
        }
        foreach ($socket->getAdditionalFileTypeAnalyzers() as $extension => $className) {
            $this->filetype_analyzers[$extension] = $className;
        }
    }

    /**
     * The types of the issues the plugins can fix (see PluginFixableIssuesInterface)
     *
     * @internal
     * @return list<string>
     */
    public function getPluginFixableIssueTypes(ProjectAnalyzer $project_analyzer): array
    {
        $issue_types = [];

        foreach ($this->plugin_classes as $plugin_class_entry) {
            $plugin_class_name = $plugin_class_entry['class'];
            $plugin = $this->loadPlugin($project_analyzer, $plugin_class_name);
            if (!$plugin instanceof PluginFixableIssuesInterface) {
                continue;
            }

            try {
                foreach ($plugin->getFixableIssues($plugin_class_entry['config']) as $issue_class) {
                    $issue_types[] = self::getDeclaredIssueType($issue_class);
                }
            } catch (Throwable $t) {
                throw new ConfigException(
                    'Failed to get the fixable issues of plugin ' . $plugin_class_name,
                    1_635_800_583,
                    $t,
                );
            }
        }

        return $issue_types;
    }

    /**
     * What the plugins add to the config `psalm --init` creates (see PluginInitInterface)
     *
     * @internal
     * @throws ConfigException if a plugin cannot be loaded or fails to answer
     */
    public function getPluginInitConfig(PluginInitContext $context): PluginInitConfig
    {
        // the order of composer.json must not change the notes
        $classes = array_column($this->plugin_classes, 'class');
        sort($classes, SORT_STRING | SORT_FLAG_CASE);

        $configs = new PluginInitConfigs();
        foreach ($classes as $class) {
            // the constructor of any other plugin isn't run
            if (!is_a($this->loadPluginClass(null, $class), PluginInitInterface::class, true)) {
                continue;
            }

            $plugin = $this->loadPlugin(null, $class);
            assert($plugin instanceof PluginInitInterface);

            try {
                $configs->add($class, ErrorHandler::runProjectCode(
                    'getting the init config of the plugin ' . $class,
                    static fn(): PluginInitConfig => $plugin->getInitConfig($context),
                ));
            } catch (Throwable $t) {
                throw new ConfigException('Failed to get the init config of plugin ' . $class, 1_635_800_585, $t);
            }
        }

        return $configs->merge();
    }

    /**
     * @internal
     * @param mixed $issue_class what a plugin declares, which Psalm may not have analysed
     * @psalm-pure
     */
    public static function getDeclaredIssueType(mixed $issue_class): string
    {
        if (!is_string($issue_class)
            || !is_a($issue_class, CodeIssue::class, true)
            || (new ReflectionClass($issue_class))->isAbstract()
        ) {
            throw new UnexpectedValueException(
                (is_string($issue_class) ? $issue_class : get_debug_type($issue_class))
                . ' is not a concrete ' . CodeIssue::class . ' class',
            );
        }

        return $issue_class::getIssueType();
    }

    /**
     * Initialises all the plugins (done once the config is fully loaded)
     */
    public function initializePlugins(ProjectAnalyzer $project_analyzer): void
    {
        $codebase = $project_analyzer->getCodebase();

        $project_analyzer->progress->debug('Initializing plugins...' . PHP_EOL);

        $socket = new PluginRegistrationSocket($this, $codebase);
        // initialize plugin classes earlier to let them hook into subsequent load process
        foreach ($this->plugin_classes as $plugin_class_entry) {
            $plugin_class_name = $plugin_class_entry['class'];
            $plugin_config = $plugin_class_entry['config'];

            $plugin = $this->loadPlugin($project_analyzer, $plugin_class_name);
            if (!$plugin instanceof PluginEntryPointInterface) {
                continue;
            }

            try {
                $perf_start = Perf\Collector::$enabled ? Perf\Collector::nowNs() : 0;
                ErrorHandler::runProjectCode(
                    'initializing the plugin ' . $plugin_class_name,
                    static function () use ($plugin, $socket, $plugin_config): void {
                        $plugin($socket, $plugin_config);
                    },
                );

                if ($perf_start !== 0) {
                    Perf\Collector::pluginInit($plugin_class_name, $perf_start);
                }
            } catch (Throwable $t) {
                throw new ConfigException(
                    'Failed to invoke plugin ' . $plugin_class_name,
                    1_635_800_582,
                    $t,
                );
            }

            $project_analyzer->progress->debug('Initialized plugin ' . $plugin_class_name . ' successfully' . PHP_EOL);
        }

        foreach ($this->filetype_scanner_paths as $extension => $path) {
            $this->filetype_scanners[$extension] = self::getPluginClassForPath($codebase, $path, FileScanner::class);
        }

        foreach ($this->filetype_analyzer_paths as $extension => $path) {
            $this->filetype_analyzers[$extension] = self::getPluginClassForPath($codebase, $path, FileAnalyzer::class);
        }

        foreach ($this->plugin_paths as $path) {
            try {
                $perf_start = Perf\Collector::$enabled ? Perf\Collector::nowNs() : 0;
                $plugin = new FileBasedPluginAdapter($path, $this, $codebase);
                $plugin($socket);

                if ($perf_start !== 0) {
                    Perf\Collector::pluginInit($this->file_plugin_classes[$path] ?? $path, $perf_start);
                }
            } catch (Throwable $e) {
                throw new ConfigException('Failed to load plugin ' . $path, 0, $e);
            }
        }

        // loads the classes: registerHooksFromClass() does not autoload
        new HtmlFunctionTainter();
        new JsonFunctionTainter();

        $socket->registerHooksFromClass(HtmlFunctionTainter::class);
        $socket->registerHooksFromClass(JsonFunctionTainter::class);

        if ($this->report_to_shepherd) {
            // the analysed project's autoloader may map Psalm\ to another installation of Psalm
            self::requirePath(__DIR__ . '/Plugin/Shepherd.php');
            $socket->registerHooksFromClass(Shepherd::class);
        }
    }

    private function loadPlugin(?ProjectAnalyzer $projectAnalyzer, string $pluginClassName): PluginInterface
    {
        if (isset($this->plugins[$pluginClassName])) {
            return $this->plugins[$pluginClassName];
        }

        $class = $this->loadPluginClass($projectAnalyzer, $pluginClassName);

        try {
            return $this->plugins[$class] = ErrorHandler::runProjectCode(
                'constructing the plugin ' . $pluginClassName,
                static fn(): PluginInterface => new $class,
            );
        } catch (Throwable $e) {
            throw new ConfigException('Failed to load plugin ' . $pluginClassName, 0, $e);
        }
    }

    /**
     * @return class-string<PluginInterface>
     */
    private function loadPluginClass(?ProjectAnalyzer $projectAnalyzer, string $pluginClassName): string
    {
        try {
            // Below will attempt to load plugins from the project directory first.
            // Failing that, it will use registered autoload chain, which will load
            // plugins from Psalm directory or phar file. If that fails as well, it
            // will fall back to project autoloader. It may seem that the last step
            // will always fail, but it's only true if project uses Composer autoloader
            if (false !== $pluginclas_class_path = $this->getComposerFilePathForClassLike($pluginClassName)) {
                $projectAnalyzer?->progress->debug(
                    'Loading plugin ' . $pluginClassName . ' via require' . PHP_EOL,
                );

                self::requirePath($pluginclas_class_path);
            } else {
                if (!self::pluginClassExists($pluginClassName)) {
                    throw new UnexpectedValueException(
                        $pluginClassName . ' is not a known class:'
                        . ' is the Composer package that provides it installed?',
                    );
                }
            }
            if (!is_a($pluginClassName, PluginInterface::class, true)) {
                throw new UnexpectedValueException($pluginClassName . ' is not a PluginInterface implementation');
            }
            return $pluginClassName;
        } catch (Throwable $e) {
            throw new ConfigException('Failed to load plugin ' . $pluginClassName, 0, $e);
        }
    }

    /**
     * @psalm-assert-if-true class-string $class
     */
    private static function pluginClassExists(string $class): bool
    {
        return ErrorHandler::runProjectCode(
            'loading the plugin ' . $class,
            static fn(): bool => class_exists($class),
        );
    }

    private static function requirePath(string $path): void
    {
        ErrorHandler::runProjectCode(
            'loading the plugin file ' . $path,
            /** @psalm-suppress UnresolvableInclude */
            static fn(): mixed => require_once($path),
        );
    }

    /**
     * Loads the file of a plugin and gives the class it declares, which extends the class: checked before the code of
     * the file runs
     *
     * @template T
     * @param  T::class $must_extend
     * @return class-string<T>
     */
    private static function getPluginClassForPath(Codebase $codebase, string $path, string $must_extend): string
    {
        $fq_class_name = FileBasedPluginAdapter::getDeclaredClass($codebase, $path, $parent);

        if ($fq_class_name === null) {
            throw new InvalidArgumentException(
                'Plugins must have at least one class in the file - ' . $path . ' has 0',
            );
        }

        if ($parent === null || strtolower($parent) !== strtolower($must_extend)) {
            throw new InvalidArgumentException(
                'This plugin must extend ' . $must_extend . ' - ' . $path . ' does not',
            );
        }

        self::requirePath($path);

        /**
         * @var class-string<T>
         */
        return $fq_class_name;
    }

    public function shortenFileName(string $to): string
    {
        if (!is_file($to)) {
            return (string) preg_replace(
                '/^' . preg_quote(rtrim($this->base_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, '/') . '/',
                '',
                $to,
                1,
            );
        }

        $from = $this->base_dir;

        // some compatibility fixes for Windows paths
        $from = is_dir($from) ? rtrim($from, '\/') . '/' : $from;
        $from = str_replace('\\', '/', $from);
        $to   = str_replace('\\', '/', $to);

        $from     = explode('/', $from);
        $to       = explode('/', $to);
        $relPath  = $to;

        foreach ($from as $depth => $dir) {
            // find first non-matching dir
            if ($dir === $to[$depth]) {
                // ignore this directory
                array_shift($relPath);
            } else {
                // get number of remaining dirs to $from
                $remaining = count($from) - $depth;
                if ($remaining > 1) {
                    // add traversals up to first matching dir
                    $padLength = (count($relPath) + $remaining - 1) * -1;
                    $relPath = array_pad($relPath, $padLength, '..');
                    break;
                }
            }
        }

        return implode('/', $relPath);
    }

    public function reportIssueInFile(string $issue_type, string $file_path): bool
    {
        $suppressible = $this->isSuppressible($issue_type);

        if ($suppressible
            && (($this->level < 3 && $this->show_mixed_issues === false)
            || ($this->level > 2 && $this->show_mixed_issues !== true))
            && in_array($issue_type, self::MIXED_ISSUES, true)
        ) {
            return false;
        }

        if ($this->mustBeIgnored($file_path)) {
            return false;
        }

        $project_analyzer = ProjectAnalyzer::getInstance();

        // if the option is set and at least one file is passed via CLI
        if ($this->hide_all_errors_except_passed_files
            && $project_analyzer->check_paths_files
            && !in_array($file_path, $project_analyzer->check_paths_files, true)) {
            return false;
        }

        if (!self::canReportIssuesOfFile($project_analyzer, $file_path)
            && ($this->hide_external_errors
                || !$this->isRequiredByReportedFile($project_analyzer, $file_path))
        ) {
            return false;
        }

        if ($suppressible && $this->getReportingLevelForFile($issue_type, $file_path) === self::REPORT_SUPPRESS) {
            return false;
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function canReportIssuesOfFile(ProjectAnalyzer $project_analyzer, string $file_path): bool
    {
        return (!$project_analyzer->full_run
                && $project_analyzer->getCodebase()->analyzer->canReportIssues($file_path))
            || $project_analyzer->canReportIssues($file_path);
    }

    private function isRequiredByReportedFile(ProjectAnalyzer $project_analyzer, string $file_path): bool
    {
        try {
            $file_storage = $project_analyzer->getCodebase()->file_storage_provider->get($file_path);
        } catch (InvalidArgumentException) {
            return false;
        }

        foreach ($file_storage->required_by_file_paths as $dependent_file_path) {
            if (self::canReportIssuesOfFile($project_analyzer, $dependent_file_path)
                && !$this->mustBeIgnored($dependent_file_path)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes the issues of $name, and those of its subclasses, unsuppressible (see isSuppressible()), unless
     * $allow_suppressions, and keeps them out of the baseline (see isBaselinable()), unless $allow_baseline. $name is
     * the name of an issue (TaintedHtml), of a class or interface issues extend (TaintedInput, MixedIssue, ...), or
     * the fully qualified name of the class of a plugin issue.
     *
     * @throws ConfigException if $name names no issue, or if the entry allows both
     */
    public function addUnsuppressibleIssue(
        string $name,
        bool $allow_suppressions = false,
        bool $allow_baseline = false,
    ): void {
        if ($allow_suppressions && $allow_baseline) {
            throw new ConfigException(
                'The entry of ' . $name . ' in <unsuppressibleIssues> allows both suppressions and the baseline',
            );
        }

        $issue_types = [];

        $issue_class = str_contains($name, '\\') ? ltrim($name, '\\') : 'Psalm\\Issue\\' . $name;

        if (class_exists($issue_class) || interface_exists($issue_class)) {
            // the issues of Psalm it is a class of, and the classes they and it extend, which can't all be suppressed
            foreach (IssueHandler::getAllIssueTypes() as $issue_type) {
                if (is_a('Psalm\\Issue\\' . $issue_type, $issue_class, true)) {
                    $issue_types[$issue_type] = true;
                }
            }

            $parents = class_parents($issue_class);
            $interfaces = class_implements($issue_class);
            $classes = [
                $issue_class,
                ...$parents === false ? [] : $parents,
                ...$interfaces === false ? [] : $interfaces,
            ];

            foreach ($classes as $class) {
                $issue_types[self::getShortName($class)] = true;
            }
        } elseif (str_contains($name, '\\')) {
            // the class of a plugin issue may only be loaded with the plugin
            $issue_types[self::getShortName($issue_class)] = true;
        } else {
            throw new ConfigException('Unknown issue type ' . $name . ' in <unsuppressibleIssues>');
        }

        if (!$allow_suppressions) {
            $this->unsuppressible_issues[] = $issue_class;
            $this->unsuppressible_issue_types += $issue_types;
        }

        if (!$allow_baseline) {
            $this->unbaselinable_issues[] = $issue_class;
            $this->unbaselinable_issue_types += $issue_types;
        }
    }

    /**
     * Whether $issue, or the issues of the type $issue names, can be suppressed, by `@psalm-suppress`,
     * <issueHandlers> or the error level: they can't if <unsuppressibleIssues> names their class or one it extends,
     * unless the entry allows suppressions. $issue can also name a class issues extend (TaintedInput, ...): its
     * issues can't all be suppressed if <unsuppressibleIssues> names one of them.
     *
     * Only the suppressions of the user are concerned: those Psalm adds around the code it analyses itself, which
     * the user didn't write (see StatementsSource::addSuppressedIssues()), still apply.
     *
     * @psalm-mutation-free
     */
    public function isSuppressible(CodeIssue|string $issue): bool
    {
        return !self::isIssueOf($issue, $this->unsuppressible_issues, $this->unsuppressible_issue_types);
    }

    /**
     * Whether the baseline can hold $issue, or the issues of the type $issue names: it can't if
     * <unsuppressibleIssues> names their class or one it extends, unless the entry allows the baseline
     *
     * @psalm-mutation-free
     */
    public function isBaselinable(CodeIssue|string $issue): bool
    {
        return !self::isIssueOf($issue, $this->unbaselinable_issues, $this->unbaselinable_issue_types);
    }

    /**
     * Whether $issue is of one of $classes, or names one of $issue_types
     *
     * @param list<string> $classes
     * @param array<string, true> $issue_types
     * @psalm-pure
     */
    private static function isIssueOf(CodeIssue|string $issue, array $classes, array $issue_types): bool
    {
        if ($classes === []) {
            return false;
        }

        if ($issue instanceof CodeIssue) {
            // the issue of a plugin can extend a class of issues <unsuppressibleIssues> names
            foreach ($classes as $class) {
                if ($issue instanceof $class) {
                    return true;
                }
            }

            $issue = $issue::class;
        }

        return isset($issue_types[self::getShortName($issue)]);
    }

    /**
     * Whether $suppressed_issues suppress all the issues of $issue_type: those Psalm adds around the code it analyses
     * itself do, and those of `@psalm-suppress` unless the issues can't all be suppressed (see isSuppressible()).
     *
     * @param array<array-key, string> $suppressed_issues
     * @psalm-mutation-free
     */
    public function suppressesIssueType(array $suppressed_issues, string $issue_type): bool
    {
        // see StatementsSource::addSuppressedIssues()
        if (isset($suppressed_issues[$issue_type])) {
            return true;
        }

        return in_array($issue_type, $suppressed_issues, true) && $this->isSuppressible($issue_type);
    }

    /**
     * @psalm-pure
     */
    private static function getShortName(string $class): string
    {
        $offset = strrpos($class, '\\');

        return $offset === false ? $class : substr($class, $offset + 1);
    }

    /**
     * @psalm-mutation-free
     */
    public function isInProjectDirs(string $file_path): bool
    {
        return $this->project_files
            && $this->project_files->allows($file_path)
            && $file_path !== $this->searched_cache_directory;
    }

    /**
     * Whether the file is in a vendor directory of the project, and not one of the files Psalm analyses
     */
    public function isLibraryFile(string $file_path): bool
    {
        // the shortened name has a vendor directory only if the path has one
        return str_contains('/' . str_replace('\\', '/', $file_path), '/vendor/')
            && !$this->isInProjectDirs($file_path)
            && str_contains('/' . str_replace('\\', '/', $this->shortenFileName($file_path)), '/vendor/');
    }

    /**
     * @psalm-mutation-free
     */
    public function isInExtraDirs(string $file_path): bool
    {
        return $this->extra_files
            && $this->extra_files->allows($file_path)
            && $file_path !== $this->searched_cache_directory;
    }

    /**
     * @psalm-mutation-free
     */
    public function mustBeIgnored(string $file_path): bool
    {
        return $this->project_files && $this->project_files->forbids($file_path);
    }

    /**
     * @psalm-mutation-free
     */
    public function trackTaintsInPath(string $file_path): bool
    {
        return !$this->taint_analysis_ignored_files
            || $this->taint_analysis_ignored_files->allows($file_path);
    }

    /**
     * Leaves the files of a directory out of the taint analysis, as `<taintAnalysis><ignoreFiles>` does: for a plugin
     * that knows code no production process runs, e.g. the tests. To be called before the analysis starts.
     *
     * @param string $directory a path as in the config: absolute or relative, with wildcards or without. One that
     *                          doesn't exist is skipped.
     * @throws ConfigException if it isn't a directory
     */
    public function ignoreTaintsInDirectory(string $directory): void
    {
        if ($directory === '') {
            throw new ConfigException('An empty path is not a directory');
        }

        $filter = clone ($this->taint_analysis_ignored_files ?? new TaintAnalysisFileFilter(false));
        $added = TaintAnalysisFileFilter::loadFromArray(
            ['allowMissingFiles' => true, 'directory' => [['name' => $directory]]],
            $this->base_dir,
            false,
        );
        foreach ($added->getDirectories() as $path) {
            $filter->addDirectory($path);
        }
        $this->taint_analysis_ignored_files = $filter;
    }

    public function getReportingLevelForIssue(CodeIssue $e): string
    {
        if (!$this->isSuppressible($e)) {
            return self::REPORT_ERROR;
        }

        $issue_type = self::getShortName($e::class);

        $reporting_level = null;

        if ($e instanceof ClassIssue) {
            $reporting_level = $this->getReportingLevelForClass($issue_type, $e->fq_classlike_name);
        } elseif ($e instanceof MethodIssue) {
            $reporting_level = $this->getReportingLevelForMethod($issue_type, $e->method_id);
        } elseif ($e instanceof FunctionIssue) {
            $reporting_level = $this->getReportingLevelForFunction($issue_type, $e->function_id);
        } elseif ($e instanceof PropertyIssue) {
            // a handler may name the property the message names, which a parent class or a trait declares
            if ($e instanceof PropertyNotSetInConstructor && $e->class_property_id !== null) {
                $reporting_level = $this->getReportingLevelForProperty($issue_type, $e->class_property_id);
            }

            $reporting_level ??= $this->getReportingLevelForProperty($issue_type, $e->property_id);
        } elseif ($e instanceof ClassConstantIssue) {
            $reporting_level = $this->getReportingLevelForClassConstant($issue_type, $e->const_id);
        } elseif ($e instanceof ArgumentIssue && $e->function_id) {
            $reporting_level = $this->getReportingLevelForArgument($issue_type, $e->function_id);
        } elseif ($e instanceof VariableIssue) {
            $reporting_level = $this->getReportingLevelForVariable($issue_type, $e->var_name);
        }

        if ($reporting_level === null) {
            $reporting_level = $this->getReportingLevelForFile($issue_type, $e->getFilePath());
        }

        // For plugin issues outside the Psalm\Issue\ namespace, getReportingLevelForFile()
        // cannot resolve the class to check ERROR_LEVEL, so we check it here directly.
        // Skip when an explicit issue handler is configured, as user config takes priority.
        if ($reporting_level === self::REPORT_ERROR
            && $e instanceof PluginIssue
            && !isset($this->issue_handlers[$issue_type])
        ) {
            $issue_level = $e::ERROR_LEVEL;

            if ($issue_level > 0 && $issue_level < $this->level) {
                $reporting_level = self::REPORT_INFO;
            }
        }

        if ($reporting_level === self::REPORT_ERROR && $this->issue_handlers !== []) {
            $parent_issue_type = self::getParentIssueType($issue_type);

            // the default level of the parent says nothing about this issue, which has its own
            if ($parent_issue_type !== null && isset($this->issue_handlers[$parent_issue_type])) {
                $reporting_level = $this->getReportingLevelForFile($parent_issue_type, $e->getFilePath());
            }
        }

        if (!$this->report_info && $reporting_level === self::REPORT_INFO) {
            $reporting_level = self::REPORT_SUPPRESS;
        }

        return $reporting_level;
    }

    /**
     * @psalm-pure
     */
    public static function getParentIssueType(string $issue_type): ?string
    {
        if (array_key_exists($issue_type, self::PARENT_ISSUE_TYPES)) {
            return self::PARENT_ISSUE_TYPES[$issue_type];
        }

        if (str_starts_with($issue_type, 'Possibly')) {
            $stripped_issue_type = (string) preg_replace('/^Possibly(False|Null)?/', '', $issue_type, 1);

            if (!str_contains($stripped_issue_type, 'Invalid') && !str_starts_with($stripped_issue_type, 'Un')) {
                $stripped_issue_type = 'Invalid' . $stripped_issue_type;
            }

            return $stripped_issue_type;
        }

        if (str_starts_with($issue_type, 'Tainted')) {
            return 'TaintedInput';
        }

        if (preg_match('/^(False|Null)[A-Z]/', $issue_type) && !strpos($issue_type, 'Reference')) {
            return preg_replace('/^(False|Null)/', 'Invalid', $issue_type, 1);
        }

        return null;
    }

    /**
     * @return array{type: string, index: int, count: int}[]
     * @psalm-mutation-free
     */
    public function getIssueHandlerSuppressions(): array
    {
        $suppressions = [];
        foreach ($this->issue_handlers as $key => $handler) {
            foreach ($handler->getFilters() as $index => $filter) {
                $suppressions[] = [
                    'type' => $key,
                    'index' => $index,
                    'count' => $filter->suppressions,
                ];
            }
        }
        return $suppressions;
    }

    /**
     * Forgets how many issues each `issueHandlers` suppression suppressed, before a run that analyses the code again
     */
    public function clearIssueHandlerSuppressions(): void
    {
        foreach ($this->issue_handlers as $handler) {
            foreach ($handler->getFilters() as $filter) {
                $filter->suppressions = 0;
            }
        }
    }

    /** @param array{type: string, index: int, count: int}[] $filters */
    public function combineIssueHandlerSuppressions(array $filters): void
    {
        foreach ($filters as $filter) {
            $this->issue_handlers[$filter['type']]->getFilters()[$filter['index']]->suppressions += $filter['count'];
        }
    }

    public function getReportingLevelForFile(string $issue_type, string $file_path): string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForFile($file_path);
        }

        // this string is replaced by scoper for Phars, so be careful
        $issue_class = 'Psalm\\Issue\\' . $issue_type;

        if (!is_a($issue_class, CodeIssue::class, true)) {
            return self::REPORT_ERROR;
        }

        $issue_level = $issue_class::ERROR_LEVEL;

        if ($issue_level > 0 && $issue_level < $this->level) {
            return self::REPORT_INFO;
        }

        return self::REPORT_ERROR;
    }

    public function getReportingLevelForClass(string $issue_type, string $fq_classlike_name): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForClass($fq_classlike_name);
        }

        return null;
    }

    public function getReportingLevelForMethod(string $issue_type, string $method_id): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForMethod($method_id);
        }

        return null;
    }

    public function getReportingLevelForFunction(string $issue_type, string $function_id): ?string
    {
        $level = null;
        if (isset($this->issue_handlers[$issue_type])) {
            $level = $this->issue_handlers[$issue_type]->getReportingLevelForFunction($function_id);

            if ($level === null && $issue_type === 'UndefinedFunction') {
                // undefined functions trigger global namespace fallback
                // so we should also check reporting levels for the symbol in global scope
                $root_function_id = (string) preg_replace('/.*\\\/', '', $function_id);
                if ($root_function_id !== $function_id) {
                    $level = $this->issue_handlers[$issue_type]->getReportingLevelForFunction($root_function_id);
                }
            }
        }

        return $level;
    }

    public function getReportingLevelForArgument(string $issue_type, string $function_id): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForArgument($function_id);
        }

        return null;
    }

    public function getReportingLevelForProperty(string $issue_type, string $property_id): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForProperty($property_id);
        }

        return null;
    }

    public function getReportingLevelForClassConstant(string $issue_type, string $constant_id): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForClassConstant($constant_id);
        }

        return null;
    }

    public function getReportingLevelForVariable(string $issue_type, string $var_name): ?string
    {
        if (isset($this->issue_handlers[$issue_type])) {
            return $this->issue_handlers[$issue_type]->getReportingLevelForVariable($var_name);
        }

        return null;
    }

    /**
     * @return array<string>
     * @psalm-mutation-free
     */
    public function getProjectDirectories(): array
    {
        if (!$this->project_files) {
            return [];
        }

        return $this->project_files->getDirectories();
    }

    /**
     * @return array<string>
     * @psalm-mutation-free
     */
    public function getProjectFiles(): array
    {
        if (!$this->project_files) {
            return [];
        }

        return $this->project_files->getFiles();
    }

    /**
     * @return array<string>
     * @psalm-mutation-free
     */
    public function getExtraDirectories(): array
    {
        if (!$this->extra_files) {
            return [];
        }

        return $this->extra_files->getDirectories();
    }

    /**
     * @psalm-mutation-free
     */
    public function reportTypeStatsForFile(string $file_path): bool
    {
        return $this->project_files
            && $this->project_files->allows($file_path)
            && $this->project_files->reportTypeStats($file_path);
    }

    /**
     * @psalm-mutation-free
     */
    public function useStrictTypesForFile(string $file_path): bool
    {
        return $this->project_files && $this->project_files->useStrictTypes($file_path);
    }

    /**
     * @return array<int, string>
     */
    public function getFileExtensions(): array
    {
        return $this->file_extensions;
    }

    /**
     * @return array<string, class-string<FileScanner>>
     */
    public function getFiletypeScanners(): array
    {
        return $this->filetype_scanners;
    }

    /**
     * @return array<string, class-string<FileAnalyzer>>
     */
    public function getFiletypeAnalyzers(): array
    {
        return $this->filetype_analyzers;
    }

    /**
     * @return array<int, string>
     */
    public function getMockClasses(): array
    {
        return $this->mock_classes;
    }

    /**
     * @param bool $populate false for overlay analysis, where each pass populates what it scanned
     */
    public function visitPreloadedStubFiles(Codebase $codebase, ?Progress $progress = null, bool $populate = true): void
    {
        if ($progress === null) {
            $progress = new VoidProgress();
        }

        $core_generic_files = [];

        foreach ([8_04_00 => '8.4', 8_06_00 => '8.6'] as $version_id => $version) {
            if (PHP_VERSION_ID < $version_id && $codebase->analysis_php_version_id >= $version_id) {
                $stub_path = dirname(__DIR__, 2) . '/stubs/Php' . str_replace('.', '', $version) . '.phpstub';

                if (!file_exists($stub_path)) {
                    throw new UnexpectedValueException('Cannot locate PHP ' . $version . ' classes');
                }

                $core_generic_files[] = $stub_path;
            }
        }

        // Genuinely-new classes from every version live in PhpVersionedClasses.phpstub (always
        // loaded via internal_stubs). When the running PHP is older than the newest of them, its
        // reflection cannot provide them, so preload the file too.
        if (PHP_VERSION_ID < 8_06_00) {
            $versioned_classes_path = dirname(__DIR__, 2) . '/stubs/PhpVersionedClasses.phpstub';

            if (!file_exists($versioned_classes_path)) {
                throw new UnexpectedValueException('Cannot locate versioned PHP classes');
            }

            $core_generic_files[] = $versioned_classes_path;
        }

        if (PHP_VERSION_ID < 8_06_00 && $codebase->analysis_php_version_id >= 8_01_00) {
            $core_generic_files[] = dirname(__DIR__, 2) . '/stubs/PhpVersionedEnums.phpstub';
        }

        $stub_files = array_merge($core_generic_files, $this->preloaded_stub_files);

        if ($stub_files === []) {
            return;
        }

        // what a preloaded stub overrides is scanned first, as it is before the other stubs: the original isn't scanned
        // once the stub declared it
        $overridden = false;
        $classlikes = self::getClassLikesOfStubs($codebase, $this->preloaded_stub_files);
        foreach (self::getOverridingClassLikes($classlikes) as $fq_classlike_name) {
            $codebase->scanner->queueClassLikeForScanning($fq_classlike_name, false, false);
            $overridden = true;
        }

        if ($overridden) {
            $codebase->scanFiles(1, 'scan.stubs');
        }

        self::scanParentsOfStubs($codebase, $classlikes);

        $user_stub_paths = [];
        foreach ($stub_files as $file_path) {
            $is_user_stub = isset($this->preloaded_stub_files[$file_path]);
            $file_path = self::normalizeStubPath($file_path);
            $codebase->scanner->addStubFileToDeepScan($file_path, !$is_user_stub);
            if ($is_user_stub) {
                $user_stub_paths[] = $file_path;
            }
        }

        $progress->debug('Registering preloaded stub files' . "\n");

        $codebase->register_stub_files = true;

        if ($populate) {
            $codebase->scanFiles(1, 'scan.stubs');
        } else {
            $codebase->scanFilesWithoutPopulating(1, 'scan.stubs');
        }

        $codebase->register_stub_files = false;

        $this->user_stub_paths += array_fill_keys($user_stub_paths, true);
        self::reportStubDocblockIssues($codebase, $user_stub_paths);

        $progress->debug('Finished registering preloaded stub files' . "\n");
    }

    /**
     * @psalm-pure
     */
    private static function normalizeStubPath(string $path): string
    {
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

        // fix mangled phar paths on Windows
        return str_starts_with($path, 'phar:\\\\') ? 'phar://' . substr($path, 7) : $path;
    }

    public function visitStubFiles(Codebase $codebase, ?Progress $progress = null): void
    {
        if ($progress === null) {
            $progress = new VoidProgress();
        }

        $dir_lvl_2 = dirname(__DIR__, 2);

        // the stubs of the libraries the scanned code uses: those declaring a class-like the scan found, or a
        // function the scanned code declares (a library of functions only is loaded through its autoloaded files)
        $library_stubs = [];
        $available_library_stubs = $this->load_library_stubs
            ? self::getLibraryStubs(
                $this->library_stubs_dir
                    ?? $dir_lvl_2 . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'libraries',
                $codebase->statements_provider->parser_cache_provider,
            )
            : [];
        foreach ($available_library_stubs as $library_stub => [$classlikes, $functions, $version_constraint]) {
            if ($version_constraint !== null
                && !$this->libraryStubMatchesInstalledVersion($library_stub, $version_constraint)
            ) {
                continue;
            }
            if (array_any(
                $classlikes,
                static fn(string $classlike): bool => $codebase->classlike_storage_provider->has($classlike),
            ) || array_any(
                $functions,
                static fn(string $function): bool
                    => $codebase->functions->isDeclaredInCode($function, $codebase->scanner),
            )) {
                $library_stubs[] = $library_stub;
                // the real definitions of the class-likes, which the stub then refines like a class the scan found
                foreach ($classlikes as $classlike) {
                    $codebase->scanner->queueClassLikeForScanning($classlike, false, false);
                }
            }
        }

        if ($library_stubs !== []) {
            $codebase->scanFiles(1, 'scan.stubs');
        }

        $stubsDir = $dir_lvl_2 . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR;
        $this->internal_stubs = [
            $stubsDir . 'CoreGenericFunctions.phpstub',
            $stubsDir . 'RecursiveTypes.phpstub',
            $stubsDir . 'CoreGenericClasses.phpstub',
            $stubsDir . 'CoreGenericIterators.phpstub',
            $stubsDir . 'CoreImmutableClasses.phpstub',
            $stubsDir . 'Reflection.phpstub',
            $stubsDir . 'SPL.phpstub',
            $stubsDir . 'CoreGenericAttributes.phpstub',
            // Genuinely-new classes introduced by a specific PHP version. Loaded on every analysis
            // version so they are known to analysis; each carries an `@since` tag, so a use is
            // reported as undefined (via the since_php_version_id check at each reference site) when
            // analysing an older PHP version without a polyfill. Version-specific *refinements* of
            // pre-existing symbols (the Php8X.phpstub files below) stay version gated so they are
            // not applied early.
            $stubsDir . 'PhpVersionedClasses.phpstub',
        ];

        if ($codebase->analysis_php_version_id >= 7_04_00) {
            $this->internal_stubs[] = $stubsDir . 'Php74.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_00_00) {
            $this->internal_stubs[] = $stubsDir . 'Php80.phpstub';
            $this->internal_stubs[] = $stubsDir . 'Php80Functions.phpstub';
            $this->internal_stubs[] = $stubsDir . 'Php80Attribute.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_01_00) {
            $this->internal_stubs[] = $stubsDir . 'Php81.phpstub';
            $this->internal_stubs[] = $stubsDir . 'Php81Functions.phpstub';
            // the enums of later versions, which are reported as undefined before their `@since` version
            $this->internal_stubs[] = $stubsDir . 'PhpVersionedEnums.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_02_00) {
            $this->internal_stubs[] = $stubsDir . 'Php82.phpstub';
            $this->internal_stubs[] = $stubsDir . 'Php82Functions.phpstub';
            $this->php_extensions['random'] = true; // random is a part of the PHP core starting from PHP 8.2
        }

        if ($codebase->analysis_php_version_id >= 8_03_00) {
            $this->internal_stubs[] = $stubsDir . 'Php83.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_04_00) {
            $this->internal_stubs[] = $stubsDir . 'Php84.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_05_00) {
            $this->internal_stubs[] = $stubsDir . 'Php85.phpstub';
        }

        if ($codebase->analysis_php_version_id >= 8_06_00) {
            $this->internal_stubs[] = $stubsDir . 'Php86.phpstub';
            $this->internal_stubs[] = $stubsDir . 'Php86Functions.phpstub';
        }

        // also the stubs of the extensions composer.json doesn't require, if the scanned code uses one of their
        // symbols: MissingExtensionRequirement reports that use. The language server visits the stubs once, before
        // the code it later sees changing, so it loads all of them.
        $ext_stubs_dir = $dir_lvl_2 . DIRECTORY_SEPARATOR . "stubs" . DIRECTORY_SEPARATOR . "extensions";
        $referenced_extensions = null;
        $extension_stubs = [];
        foreach ($this->php_extensions as $ext => $enabled) {
            $stub_path = $ext_stubs_dir . DIRECTORY_SEPARATOR . "$ext.phpstub";
            if ($enabled === null && $codebase->language_server) {
                $enabled = true;
            } elseif ($enabled === null) {
                $referenced_extensions ??= self::getReferencedExtensions();
                $enabled = isset($referenced_extensions[$ext]);
            }
            if ($enabled) {
                $extension_stubs[$stub_path] = $ext;
            }
        }
        $this->internal_stubs = [...$this->internal_stubs, ...array_keys($extension_stubs), ...$library_stubs];

        foreach ($this->internal_stubs as $stub_path) {
            if (!file_exists($stub_path)) {
                throw new UnexpectedValueException('Cannot locate ' . $stub_path);
            }
        }

        $stub_files = array_merge($this->internal_stubs, $this->stub_files);

        if ($this->use_phpstorm_meta_path) {
            $phpstorm_meta_path = $this->base_dir . DIRECTORY_SEPARATOR . '.phpstorm.meta.php';

            if (is_file($phpstorm_meta_path)) {
                $stub_files[] = $phpstorm_meta_path;
            } elseif (is_dir($phpstorm_meta_path)) {
                $phpstorm_meta_path = (string) realpath($phpstorm_meta_path);
                $phpstorm_meta_files = glob($phpstorm_meta_path . '/*.meta.php', GLOB_NOSORT);

                foreach ($phpstorm_meta_files ?: [] as $glob) {
                    if (is_file($glob) && realpath(dirname($glob)) === $phpstorm_meta_path) {
                        $stub_files[] = $glob;
                    }
                }
            }
        }

        self::scanParentsOfStubs($codebase, self::getClassLikesOfStubs($codebase, $this->stub_files));

        $user_stub_paths = [];
        $this->extension_stub_paths = [];
        foreach ($stub_files as $original_path) {
            $is_user_stub = isset($this->stub_files[$original_path]);
            $file_path = self::normalizeStubPath($original_path);
            $codebase->scanner->addStubFileToDeepScan($file_path, !$is_user_stub);
            if (isset($extension_stubs[$original_path])) {
                $this->extension_stub_paths[$file_path] = $extension_stubs[$original_path];
            }
            if ($is_user_stub) {
                $user_stub_paths[] = $file_path;
            }
        }

        $progress->debug('Registering stub files' . "\n");

        $codebase->register_stub_files = true;

        $codebase->scanFiles(1, 'scan.stubs');

        $progress->debug('Finished registering stub files' . "\n");

        $codebase->register_stub_files = false;

        $this->user_stub_paths += array_fill_keys($user_stub_paths, true);
        self::reportStubDocblockIssues($codebase, $user_stub_paths);
    }

    /**
     * The extensions whose stubs declare a class-like, function or constant the scanned files reference: also the
     * parents, interfaces and traits of their class-likes
     *
     * @return array<string, true>
     */
    private static function getReferencedExtensions(): array
    {
        $extensions = [];
        foreach (FileStorageProvider::getAll() as $file_storage) {
            $extensions += $file_storage->referenced_extensions;

            foreach ([
                $file_storage->referenced_classlikes,
                $file_storage->required_classes,
                $file_storage->required_interfaces,
            ] as $classlikes) {
                foreach ($classlikes as $classlike_lc => $_) {
                    foreach (ExtensionStubSymbols::getExtensions($classlike_lc) as $extension) {
                        $extensions[$extension] = true;
                    }
                }
            }
        }

        return $extensions;
    }

    /**
     * The library stubs of $dir, `<vendor>/<package>.phpstub`, with the class-likes, the functions and the optional
     * `@psalm-package-version` constraint each of them declares
     *
     * @return array<string, array{list<string>, list<lowercase-string>, ?string}>
     */
    private static function getLibraryStubs(string $dir, ?ParserCacheProvider $parser_cache_provider): array
    {
        $contents = [];
        // scandir() rather than glob(), which doesn't list the files of a phar
        $vendors = is_dir($dir) ? scandir($dir) : false;
        foreach ($vendors === false ? [] : $vendors as $vendor) {
            $vendor_dir = $dir . DIRECTORY_SEPARATOR . $vendor;
            if (str_starts_with($vendor, '.') || !is_dir($vendor_dir)) {
                continue;
            }

            $files = scandir($vendor_dir);
            foreach ($files === false ? [] : $files as $file) {
                if (str_ends_with($file, '.phpstub')) {
                    $path = $vendor_dir . DIRECTORY_SEPARATOR . $file;
                    // without the lock safeFileGetContents() takes, which a file of a phar can't be given
                    $contents[$path] = (string) file_get_contents($path);
                }
            }
        }

        // parsing them takes ~6 % of a warm run on a small project: the index of the same files is read from the cache
        $hash = hash_init('xxh128');
        foreach ($contents as $path => $file_contents) {
            hash_update($hash, $path . "\0" . strlen($file_contents) . "\0" . $file_contents);
        }
        $hash = hash_final($hash);

        if (array_key_exists($hash, self::$library_stubs)) {
            return self::$library_stubs[$hash];
        }

        $cached = $parser_cache_provider?->loadLibraryStubIndex($dir, $hash);
        if ($cached !== null) {
            return self::$library_stubs[$hash] = $cached;
        }

        $parser = (new ParserFactory())->createForHostVersion();
        $library_stubs = [];
        foreach ($contents as $path => $file_contents) {
            $stmts = (new NodeTraverser(new NameResolver()))->traverse($parser->parse($file_contents) ?? []);

            $classlikes = [];
            foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $classlike) {
                if ($classlike->namespacedName !== null) {
                    $classlikes[] = $classlike->namespacedName->toString();
                }
            }

            $functions = [];
            foreach ((new NodeFinder())->findInstanceOf($stmts, Function_::class) as $function) {
                if ($function->namespacedName !== null) {
                    $functions[] = strtolower($function->namespacedName->toString());
                }
            }

            $version_constraint = preg_match(
                '/^\s*\/\/\s*@psalm-package-version\s+(\S[^\r\n]*)/m',
                $file_contents,
                $match,
            ) === 1 ? trim($match[1]) : null;

            $library_stubs[$path] = [$classlikes, $functions, $version_constraint];
        }

        $parser_cache_provider?->saveLibraryStubIndex($dir, $hash, $library_stubs);

        return self::$library_stubs[$hash] = $library_stubs;
    }

    /**
     * Whether a library stub's `@psalm-package-version` constraint matches the version of `<vendor>/<package>`
     * installed in the project; returns true when the package or its numeric version is unknown (fail-open).
     */
    private function libraryStubMatchesInstalledVersion(string $stub_path, string $version_constraint): bool
    {
        $package = strtolower(basename(dirname($stub_path)) . '/' . basename($stub_path, '.phpstub'));
        $installed_version = $this->installed_composer_packages[$package]['version'] ?? null;
        if ($installed_version === null) {
            return true;
        }

        $version_parser = new VersionParser();
        try {
            $normalized = $version_parser->normalize($installed_version);
        } catch (UnexpectedValueException) {
            return true;
        }

        if (!preg_match('/^\d+\./', $normalized)) {
            return true;
        }

        try {
            return $version_parser->parseConstraints($version_constraint)
                ->matches(new Constraint('==', $normalized));
        } catch (UnexpectedValueException) {
            return true;
        }
    }

    /**
     * Scans the parents, interfaces and traits of the class-likes of the stubs before the stubs. The scan of the stubs
     * queues them too, but scans them last: if the file of a parent also declares a class-like of a stub, that
     * declaration would replace the one of the stub.
     *
     * @param list<ClassLike> $classlikes those of the stubs
     */
    private static function scanParentsOfStubs(Codebase $codebase, array $classlikes): void
    {
        $declared = [];
        // each parent => whether its file is scanned deep (see ClassLikeNodeScanner)
        $parents = [];

        foreach ($classlikes as $classlike) {
            if ($classlike->namespacedName !== null) {
                $declared[$classlike->namespacedName->toLowerString()] = true;
            }

            $interfaces = match (true) {
                $classlike instanceof Interface_ => $classlike->extends,
                $classlike instanceof Class_, $classlike instanceof Enum_ => $classlike->implements,
                default => [],
            };

            foreach ($interfaces as $interface) {
                $parents[$interface->toString()] ??= false;
            }

            if ($classlike instanceof Class_ && $classlike->extends !== null) {
                $parents[$classlike->extends->toString()] = true;
            }

            foreach ($classlike->getTraitUses() as $trait_use) {
                foreach ($trait_use->traits as $trait) {
                    $parents[$trait->toString()] = true;
                }
            }
        }

        $queued = false;

        foreach ($parents as $parent => $analyze_too) {
            // the stub is the file of a parent that a stub declares
            if (!isset($declared[strtolower($parent)])) {
                $codebase->scanner->queueClassLikeForScanning(
                    $codebase->classlikes->getUnAliasedName($parent),
                    $analyze_too,
                    false,
                );
                $queued = true;
            }
        }

        if ($queued) {
            // the functions and constants of these files are known in every file, like those of the stubs
            $codebase->register_autoload_files = true;
            $codebase->scanFilesWithoutPopulating(1, 'scan.stubs');
            $codebase->register_autoload_files = false;
        }
    }

    /**
     * @param array<string, string> $stub_files
     * @return list<ClassLike>
     */
    private static function getClassLikesOfStubs(Codebase $codebase, array $stub_files): array
    {
        $classlikes = [];
        foreach ($stub_files as $stub_file) {
            $classlikes = [...$classlikes, ...self::getClassLikesOfStub($codebase, $stub_file)];
        }

        return $classlikes;
    }

    /**
     * The class-likes a stub declares, with resolved names
     *
     * @return list<ClassLike>
     */
    private static function getClassLikesOfStub(Codebase $codebase, string $file_path): array
    {
        $file_path = self::normalizeStubPath($file_path);

        // a plugin may add a stub that doesn't exist, which the scan skips
        if (!$codebase->file_provider->fileExists($file_path) || $codebase->file_provider->isDirectory($file_path)) {
            return [];
        }

        $stmts = $codebase->statements_provider->getStatementsForFile(
            $file_path,
            $codebase->analysis_php_version_id,
            $codebase->diff_methods || $codebase->diff_run || $codebase->language_server,
            is_stub_file: true,
        );
        // as when the stub is scanned, an invalid import doesn't stop it
        $stmts = (new NodeTraverser(new NameResolver(new Collecting())))->traverse($stmts);
        // the scan of the stub reads the statements again, without what the resolver changed
        $codebase->statements_provider->evictStatements($file_path);

        $declared = [];

        return self::findScannedClassLikes($codebase, $file_path, $stmts, $declared);
    }

    /**
     * Leaves out the class-likes of the branches the scan skips (see ReflectorVisitor::enterBranch())
     *
     * @param array<Node> $stmts
     * @param array<lowercase-string, 'class'|'interface'|'enum'> $declared what the stub declares before the
     *      statements, outside of any condition
     * @return list<ClassLike>
     */
    private static function findScannedClassLikes(
        Codebase $codebase,
        string $file_path,
        array $stmts,
        array &$declared,
        bool $in_condition = false,
    ): array {
        $classlikes = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_) {
                $found = self::findScannedClassLikes($codebase, $file_path, $stmt->stmts, $declared);
                $classlikes = [...$classlikes, ...$found];
            } elseif ($stmt instanceof If_) {
                foreach ([$stmt, ...$stmt->elseifs, ...($stmt->else ? [$stmt->else] : [])] as $branch) {
                    $enter = $branch instanceof Else_
                        ? true
                        : ExpressionResolver::enterConditional($codebase, $file_path, $branch->cond, $declared);

                    if ($enter !== false) {
                        $found = self::findScannedClassLikes($codebase, $file_path, $branch->stmts, $declared, true);
                        $classlikes = [...$classlikes, ...$found];
                    }

                    if ($enter === true) {
                        break;
                    }
                }
            } else {
                if (!$in_condition && $stmt instanceof ClassLike && $stmt->namespacedName !== null) {
                    $kind = match (true) {
                        $stmt instanceof Interface_ => 'interface',
                        $stmt instanceof Enum_ => 'enum',
                        $stmt instanceof Class_ => 'class',
                        default => null,
                    };

                    if ($kind !== null) {
                        $declared[$stmt->namespacedName->toLowerString()] = $kind;
                    }
                }

                $found = (new NodeFinder())->findInstanceOf([$stmt], ClassLike::class);
                $classlikes = [...$classlikes, ...array_values($found)];
            }
        }

        return $classlikes;
    }

    /**
     * The class-likes marked `@psalm-stub-override`, themselves or one of their methods
     *
     * @param list<ClassLike> $classlikes those of the stubs
     * @return list<string>
     */
    private static function getOverridingClassLikes(array $classlikes): array
    {
        $overriding = [];
        foreach ($classlikes as $classlike) {
            if ($classlike->namespacedName === null) {
                continue;
            }

            foreach ([$classlike, ...$classlike->getMethods()] as $node) {
                $doc_comment = $node->getDocComment();

                if ($doc_comment !== null
                    // an unknown `@psalm-` tag is reported when the stub is scanned
                    && isset(DocComment::parsePreservingLength($doc_comment, true)->tags['psalm-stub-override'])
                ) {
                    $overriding[] = $classlike->namespacedName->toString();
                    break;
                }
            }
        }

        return $overriding;
    }

    /**
     * Reports again the docblock issues of the stubs the config and the plugins add, which a scan of changed files
     * doesn't visit
     *
     * @internal
     */
    public function reportUserStubDocblockIssues(Codebase $codebase): void
    {
        self::reportStubDocblockIssues($codebase, array_keys($this->user_stub_paths));
    }

    /**
     * Reports the docblock issues of the stubs the config and the plugins add, which aren't analyzed (the analysis
     * reports those of the code it analyzes): they are kept in the storages of the stubs, so that they are reported
     * again when those come from the cache
     *
     * @param list<string> $file_paths
     */
    private static function reportStubDocblockIssues(Codebase $codebase, array $file_paths): void
    {
        foreach ($file_paths as $file_path) {
            if (!$codebase->file_storage_provider->has($file_path)) {
                continue;
            }

            $file_storage = $codebase->file_storage_provider->get($file_path);
            $issues = $file_storage->docblock_issues;

            foreach ($file_storage->functions as $function_storage) {
                $issues = [...$issues, ...$function_storage->docblock_issues];
            }

            foreach ($file_storage->classlikes_in_file as $fq_classlike_name) {
                if (!$codebase->classlike_storage_provider->has($fq_classlike_name)) {
                    continue;
                }

                $classlike_storage = $codebase->classlike_storage_provider->get($fq_classlike_name);
                $issues = [...$issues, ...$classlike_storage->docblock_issues];

                foreach ($classlike_storage->methods as $method_storage) {
                    $issues = [...$issues, ...$method_storage->docblock_issues];
                }
            }

            foreach ($issues as $issue) {
                // a class of the stub may be declared by another file too
                if ($issue->code_location->file_path === $file_path) {
                    IssueBuffer::maybeAddStubIssue($issue);
                }
            }
        }
    }

    public function getCacheDirectory(): ?string
    {
        if ($this->cache_directory === null || $this->read_only_cache) {
            return null;
        }

        if ($this->cache_directory_initialized) {
            return $this->cache_directory;
        }

        $cwd = null;

        if ($this->resolve_from_config_file) {
            $cwd = getcwd();
            chdir($this->base_dir);
        }

        try {
            if (!is_dir($this->cache_directory)) {
                try {
                    if (mkdir($this->cache_directory, 0777, true) === false) {
                        // any other error than directory already exists/permissions issue
                        throw new RuntimeException('Failed to create Psalm cache directory for unknown reasons');
                    }
                } catch (RuntimeException $e) {
                    if (!is_dir($this->cache_directory)) {
                        // rethrow the error with default message
                        // it contains the reason why creation failed
                        throw $e;
                    }
                }
            }
        } finally {
            if ($cwd) {
                chdir($cwd);
            }
        }

        $this->cache_directory_initialized = true;

        return $this->cache_directory;
    }

    public function getGlobalCacheDirectory(): ?string
    {
        return $this->global_cache_directory;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPredefinedConstants(): array
    {
        return $this->predefined_constants;
    }

    public function collectPredefinedConstants(): void
    {
        $this->collected_constants = get_defined_constants();
        $this->predefined_constants = $this->collected_constants;
    }

    /**
     * @internal
     * @psalm-external-mutation-free
     */
    public function restorePredefinedConstants(): void
    {
        $this->predefined_constants = $this->collected_constants;
    }

    /**
     * The autoloader defined these constants in this process, but no file declares them any more
     *
     * @internal
     * @param list<string> $const_names
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetPredefinedConstants(array $const_names): void
    {
        $user_constants = get_defined_constants(true)['user'] ?? [];

        foreach ($const_names as $const_name) {
            if (array_key_exists($const_name, $user_constants)) {
                unset($this->predefined_constants[$const_name]);
            }
        }
    }

    /**
     * The autoloader declared these functions in this process, but the file it included has changed
     *
     * @internal
     * @param list<string> $function_names
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetPredefinedFunctions(array $function_names): void
    {
        $functions = array_intersect_key($this->predefined_functions, array_flip($function_names));

        foreach (array_keys($functions) as $function_name) {
            if ((new ReflectionFunction($function_name))->isUserDefined()) {
                unset($this->predefined_functions[$function_name]);
            }
        }
    }

    /**
     * @return array<callable-string, bool>
     */
    public function getPredefinedFunctions(): array
    {
        return $this->predefined_functions;
    }

    public function collectPredefinedFunctions(): void
    {
        $defined_functions = get_defined_functions();
        foreach ($defined_functions['user'] as $function_name) {
            $file_name = (new ReflectionFunction($function_name))->getFileName();
            if ($file_name !== false && $this->isInUnrequiredPackage($file_name)) {
                continue;
            }

            $this->predefined_functions[$function_name] = true;
        }
        foreach ($defined_functions['internal'] as $function_name) {
            $this->predefined_functions[$function_name] = true;
        }
    }

    /**
     * The install paths of the Composer packages, in Psalm's process or in the project's vendor directory, that the
     * project doesn't depend on, like the polyfills Psalm itself requires, or that Psalm has in a version of its own:
     * their functions don't exist when the project runs.
     *
     * @return array<string, true> canonical paths
     */
    private function getUnrequiredPackagePaths(): array
    {
        if ($this->unrequired_package_paths !== null) {
            return $this->unrequired_package_paths;
        }

        $install_paths = [];
        foreach (InstalledVersions::getAllRawData() as $installed) {
            foreach ($installed['versions'] as $name => $package) {
                if (isset($package['install_path']) && $name !== $installed['root']['name']) {
                    $install_paths[] = [$name, $package['install_path']];
                }
            }
        }

        $project_paths = [];
        $composer_dir = $this->getProjectVendorDir() . DIRECTORY_SEPARATOR . 'composer';
        foreach (self::readInstalledPackages($this->getProjectInstalledJsonPath()) as $package) {
            if ($package['install_path'] !== null) {
                $path = Path::makeAbsolute($package['install_path'], $composer_dir);
                $install_paths[] = [$package['name'], $path];
                $project_paths[strtolower($package['name'])] = realpath($path);
            }
        }

        $project_packages = $this->project_packages ??= $this->readProjectPackageNames();
        $paths = [];
        foreach ($install_paths as [$name, $path]) {
            $project_path = $project_paths[strtolower($name)] ?? false;
            if (!isset($project_packages[strtolower($name)])
                || ($project_path !== false && $project_path !== realpath($path))
            ) {
                $paths[Path::canonicalize($path)] = true;
            }
        }

        return $this->unrequired_package_paths = $paths;
    }

    /**
     * Replaces the packages read from the project's composer.json, for the functions collected from now on
     *
     * @internal
     * @param array<lowercase-string, true> $project_packages
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function setProjectPackages(array $project_packages): void
    {
        $this->project_packages = $project_packages;
        $this->unrequired_package_paths = null;
        $this->in_unrequired_package = [];
    }

    /**
     * @internal
     */
    public function isInUnrequiredPackage(string $file_path): bool
    {
        if (isset($this->in_unrequired_package[$file_path])) {
            return $this->in_unrequired_package[$file_path];
        }

        // called for every function defined in Psalm's process and every Config: look up the file's directories
        // instead of comparing it with every package path
        $package_paths = $this->getUnrequiredPackagePaths();
        $in_package = false;
        for ($path = Path::canonicalize($file_path); $path !== ''; $path = $parent) {
            if (isset($package_paths[$path])) {
                $in_package = true;
                break;
            }

            $parent = Path::getDirectory($path);
            if ($parent === $path) {
                break;
            }
        }

        return $this->in_unrequired_package[$file_path] = $in_package;
    }

    /**
     * The packages the project's composer.json requires, directly or through other packages but not through Psalm
     *
     * @return array<lowercase-string, true>
     */
    private function readProjectPackageNames(): array
    {
        $composer_json = $this->readProjectComposerJson();
        if ($composer_json === null) {
            return [];
        }

        $requires_by_name = [];
        foreach (self::readInstalledPackages($this->getProjectInstalledJsonPath()) as $package) {
            foreach ([$package['name'], ...$package['replace']] as $name) {
                $requires_by_name[strtolower((string) $name)] = [$package['name'], $package['require']];
            }
        }

        $queue = [];
        if (isset($composer_json['require']) && is_array($composer_json['require'])) {
            $queue = array_keys($composer_json['require']);
        }
        if (isset($composer_json['require-dev']) && is_array($composer_json['require-dev'])) {
            $queue = [...$queue, ...array_keys($composer_json['require-dev'])];
        }

        $project_packages = [];
        while (($name = array_pop($queue)) !== null) {
            $name = strtolower((string) $name);
            if ($name === 'vimeo/psalm' || $name === 'psalm/phar' || !isset($requires_by_name[$name])) {
                continue;
            }

            [$package_name, $requires] = $requires_by_name[$name];
            $package_name = strtolower($package_name);
            if (!isset($project_packages[$package_name])) {
                $project_packages[$package_name] = true;
                $queue = [...$queue, ...$requires];
            }
        }

        return $project_packages;
    }

    /**
     * The directory with the composer.json of the project: the one of the config file, or the nearest above it that
     * has one (a config kept in `build/` or `ci/`)
     *
     * @internal
     */
    public function getProjectRoot(): string
    {
        $dir = $this->base_dir;

        while (!is_file(Composer::getJsonFilePath($dir))) {
            $parent = dirname($dir);

            if ($parent === $dir) {
                return $this->base_dir;
            }

            $dir = $parent;
        }

        return $dir;
    }

    private function readProjectComposerJson(): ?array
    {
        $composer_json_path = Composer::getJsonFilePath($this->getProjectRoot());
        $composer_json = is_file($composer_json_path)
            ? json_decode((string) file_get_contents($composer_json_path), true)
            : null;
        if (!is_array($composer_json)) {
            return null;
        }

        return $composer_json;
    }

    /**
     * @throws UnexpectedValueException if the project has a composer.json that can't be read
     */
    private function readValidProjectComposerJson(): ?array
    {
        $composer_json = $this->readProjectComposerJson();
        $composer_json_path = Composer::getJsonFilePath($this->getProjectRoot());
        if ($composer_json === null && is_file($composer_json_path)) {
            throw new UnexpectedValueException(
                'Invalid composer.json at ' . $composer_json_path
                . (json_last_error() === JSON_ERROR_NONE ? '' : ': ' . json_last_error_msg()),
            );
        }

        return $composer_json;
    }

    /**
     * The directory Composer installs the project's packages in: COMPOSER_VENDOR_DIR, or the vendor-dir of its
     * composer.json, or vendor
     */
    private function getProjectVendorDir(): string
    {
        $vendor_dir = Composer::getVendorDirFromEnvironment();

        return $vendor_dir !== null
            ? Path::makeAbsolute($vendor_dir, $this->getProjectRoot())
            : self::getVendorDir($this->readProjectComposerJson(), $this->getProjectRoot());
    }

    /**
     * The Composer packages of the project and of Psalm's own installation, the project's first, with absolute
     * install paths
     *
     * @internal
     * @return list<array{
     *     name: string,
     *     version: ?string,
     *     install_path: string,
     *     issues: ?string,
     *     source: ?string,
     *     plugin_class: ?string
     * }>
     */
    public function getInstalledPackages(): array
    {
        $packages = [];
        foreach ([$this->getProjectInstalledJsonPath(), self::getPsalmInstalledJsonPath()] as $installed_path) {
            foreach (self::readInstalledPackages($installed_path) as $package) {
                $key = strtolower($package['name']);
                if ($package['install_path'] !== null && !isset($packages[$key])) {
                    $packages[$key] = [
                        'name' => $package['name'],
                        'version' => $package['version'],
                        'install_path' => Path::makeAbsolute($package['install_path'], dirname($installed_path)),
                        'issues' => $package['issues'],
                        'source' => $package['source'],
                        'plugin_class' => $package['plugin_class'],
                    ];
                }
            }
        }

        return array_values($packages);
    }

    /**
     * The packages of an installed.json
     *
     * @return list<array{
     *     name: string,
     *     install_path: ?string,
     *     require: list<array-key>,
     *     replace: list<array-key>,
     *     plugin_class: ?string,
     *     version: ?string,
     *     issues: ?string,
     *     source: ?string
     * }>
     */
    private static function readInstalledPackages(string $installed_path): array
    {
        $installed = is_file($installed_path) ? json_decode((string) file_get_contents($installed_path), true) : null;
        if (!is_array($installed) || !isset($installed['packages']) || !is_array($installed['packages'])) {
            return [];
        }

        $packages = [];
        foreach (array_filter($installed['packages'], is_array(...)) as $package) {
            if (isset($package['name']) && is_string($package['name'])) {
                $packages[] = [
                    'name' => $package['name'],
                    'install_path' => isset($package['install-path']) && is_string($package['install-path'])
                        ? $package['install-path']
                        : null,
                    'require' => isset($package['require']) && is_array($package['require'])
                        ? array_keys($package['require'])
                        : [],
                    'replace' => isset($package['replace']) && is_array($package['replace'])
                        ? array_keys($package['replace'])
                        : [],
                    'plugin_class' => isset($package['extra']['psalm']['pluginClass'])
                        && is_array($package['extra'])
                        && is_array($package['extra']['psalm'])
                        && is_string($package['extra']['psalm']['pluginClass'])
                            ? $package['extra']['psalm']['pluginClass']
                            : null,
                    'version' => isset($package['version']) && is_string($package['version'])
                        ? $package['version']
                        : null,
                    'issues' => isset($package['support']['issues'])
                        && is_array($package['support'])
                        && is_string($package['support']['issues'])
                            ? $package['support']['issues']
                            : null,
                    'source' => isset($package['source']['url'])
                        && is_array($package['source'])
                        && is_string($package['source']['url'])
                            ? $package['source']['url']
                            : null,
                ];
            }
        }

        return $packages;
    }

    private static function resolvePath(string $path): string
    {
        $real_path = realpath($path);

        return $real_path === false ? Path::canonicalize($path) : $real_path;
    }

    private function getProjectInstalledJsonPath(): string
    {
        return $this->getProjectVendorDir() . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
    }

    /**
     * The installed.json of Psalm's own installation: it lists the first-party plugins Psalm requires, which a
     * project outside Psalm's vendor directory (a phar, a global install) does not have
     *
     * @psalm-pure
     */
    private static function getPsalmInstalledJsonPath(): string
    {
        return dirname((string) (new ReflectionClass(InstalledVersions::class))->getFileName())
            . DIRECTORY_SEPARATOR . 'installed.json';
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setIncludeCollector(IncludeCollector $include_collector): void
    {
        $this->include_collector = $include_collector;
    }

    public function visitComposerAutoloadFiles(ProjectAnalyzer $project_analyzer, ?Progress $progress = null): void
    {
        if ($progress === null) {
            $progress = new VoidProgress();
        }

        if (!$this->include_collector) {
            throw new LogicException("IncludeCollector should be set at this point");
        }

        $vendor_autoload_files_path = $this->getProjectVendorDir()
            . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_files.php';

        if (file_exists($vendor_autoload_files_path)) {
            $this->include_collector->runAndCollect(
                static fn(): array =>
                    /**
                     * @psalm-suppress UnresolvableInclude
                     * @var string[]
                     */
                    require $vendor_autoload_files_path,
            );
        }

        $codebase = $project_analyzer->getCodebase();

        $this->collectPredefinedFunctions();

        if ($this->autoloader) {
            // somee classes that we think are missing may not actually be missing
            // as they might be autoloadable once we require the autoloader below
            $codebase->classlikes->forgetMissingClassLikes();

            $autoloader = $this->autoloader;
            $class_loaders_before = self::getRegisteredClassLoaders();
            $this->include_collector->runAndCollect(
                fn() => ErrorHandler::runProjectCode(
                    'loading the autoloader ' . $autoloader,
                    $this->requireAutoloader(...),
                ),
            );

            foreach (self::getRegisteredClassLoaders() as $class_loader) {
                if (!in_array($class_loader, $class_loaders_before, true)) {
                    $this->config_autoloader_class_loaders[] = $class_loader;
                }
            }
        }

        $this->collectPredefinedConstants();

        $autoload_included_files = array_filter(
            $this->include_collector->getFilteredIncludedFiles(),
            fn(string $file_path): bool => !$this->isInUnrequiredPackage($file_path),
        );

        if ($autoload_included_files) {
            $progress->debug('Registering autoloaded files' . "\n");

            $file_paths = [];
            foreach ($autoload_included_files as $file_path) {
                $file_path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file_path);
                $progress->debug('   ' . $file_path . "\n");
                $file_paths[$file_path] = $file_path;
            }

            $codebase->scanAutoloadedFiles($file_paths);

            $progress->debug('Finished registering autoloaded files' . "\n");
        }
    }

    /** @return string|false */
    public function getComposerFilePathForClassLike(string $fq_classlike_name): string|bool
    {
        foreach ($this->autoloaders as $autoloader) {
            $f = $autoloader->findFile($fq_classlike_name);
            if ($f !== false) {
                return $f;
            }
        }
        return false;
    }

    /**
     * ClassLoader::getRegisteredLoaders() leaves out the loaders created without a vendor directory
     *
     * @return list<ClassLoader>
     */
    private static function getRegisteredClassLoaders(): array
    {
        $class_loaders = [];
        foreach (spl_autoload_functions() as $autoload_function) {
            if (is_array($autoload_function) && $autoload_function[0] instanceof ClassLoader) {
                $class_loaders[] = $autoload_function[0];
            }
        }

        return $class_loaders;
    }

    /**
     * Whether a Composer class loader of the project has a file for the class-like, outside the packages the project
     * doesn't depend on
     *
     * @internal
     */
    public function isClassLikeInProjectAutoloaders(string $fq_classlike_name): bool
    {
        $file_path = $this->getComposerFilePathForClassLike($fq_classlike_name);
        if ($file_path !== false && !$this->isInUnrequiredPackage($file_path)) {
            return true;
        }

        foreach ($this->config_autoloader_class_loaders as $class_loader) {
            $file_path = $class_loader->findFile($fq_classlike_name);
            if ($file_path !== false && !$this->isInUnrequiredPackage($file_path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finds files on disk for class-likes that were previously not found,
     * bypassing Composer's internal $missingClasses cache.
     *
     * Note: classes only discoverable through a custom non-Composer autoloader
     * (`autoloader=` script) are not detected.
     *
     * @internal
     * @param list<string> $fq_classlike_names
     * @return list<string>
     */
    public function findFilesForMissingClassLikes(array $fq_classlike_names): array
    {
        if ($fq_classlike_names === []) {
            return [];
        }

        $loaders = [];
        foreach ($this->autoloaders as $autoloader) {
            $loader = new ClassLoader();
            $loader->addClassMap($autoloader->getClassMap());
            foreach ($autoloader->getPrefixesPsr4() as $prefix => $paths) {
                $loader->setPsr4($prefix, $paths);
            }
            $loader->setPsr4('', $autoloader->getFallbackDirsPsr4());
            foreach ($autoloader->getPrefixes() as $prefix => $paths) {
                $loader->set($prefix, $paths);
            }
            $loader->set('', $autoloader->getFallbackDirs());
            $loader->setUseIncludePath($autoloader->getUseIncludePath());
            $loader->setClassMapAuthoritative($autoloader->isClassMapAuthoritative());
            $loaders[] = $loader;
        }

        $found = [];
        foreach ($fq_classlike_names as $fq_classlike_name) {
            $file_path = null;
            foreach ($loaders as $loader) {
                $file = $loader->findFile($fq_classlike_name);
                if ($file !== false && file_exists($file)) {
                    $file_path = $file;
                    break;
                }
            }

            $file_path ??= $this->eventDispatcher->dispatchClassFilePath($fq_classlike_name);

            if ($file_path !== null) {
                $found[] = $file_path;
            }
        }

        return $found;
    }

    public function getPotentialComposerFilePathForClassLike(string $class): ?string
    {
        if (!$this->autoloaders) {
            return null;
        }

        $psr4_prefixes = reset($this->autoloaders)->getPrefixesPsr4();

        // PSR-4 lookup
        $logicalPathPsr4 = str_replace('\\', DIRECTORY_SEPARATOR, $class) . '.php';

        $candidate_path = null;

        $maxDepth = 0;

        $subPath = $class;
        while (false !== $lastPos = strrpos($subPath, '\\')) {
            $subPath = substr($subPath, 0, $lastPos);
            $search = $subPath . '\\';
            if (isset($psr4_prefixes[$search])) {
                $depth = substr_count($search, '\\');
                $pathEnd = DIRECTORY_SEPARATOR . substr($logicalPathPsr4, $lastPos + 1);

                foreach ($psr4_prefixes[$search] as $dir) {
                    $dir = realpath($dir);

                    if ($dir
                        && $depth > $maxDepth
                        && $this->isInProjectDirs($dir . DIRECTORY_SEPARATOR . 'testdummy.php')
                    ) {
                        $maxDepth = $depth;
                        $candidate_path = (string) realpath($dir) . $pathEnd;
                    }
                }
            }
        }

        return $candidate_path;
    }

    public static function removeCacheDirectory(string $dir): void
    {
        clearstatcache(true, $dir);
        if (is_dir($dir)) {
            $objects = scandir($dir, SCANDIR_SORT_NONE);

            if ($objects === false) {
                throw new UnexpectedValueException('Not expecting false here');
            }

            foreach ($objects as $object) {
                if ($object === '.' || $object === '..') {
                    continue;
                }

                $full_path = $dir . '/' . $object;

                // if it was deleted in the meantime/race condition with other psalm process
                clearstatcache(true, $full_path);
                if (!file_exists($full_path)) {
                    continue;
                }

                if (is_dir($full_path)) {
                    self::removeCacheDirectory($full_path);
                } else {
                    $fp = fopen($full_path, 'c');
                    if ($fp === false) {
                        continue;
                    }

                    $max_wait_cycles = 5;
                    $has_lock = false;
                    while ($max_wait_cycles > 0) {
                        if (flock($fp, LOCK_EX)) {
                            $has_lock = true;
                            break;
                        }
                        $max_wait_cycles--;
                        usleep(50_000);
                    }

                    try {
                        if (!$has_lock) {
                            throw new RuntimeException('Could not acquire lock for deletion of ' . $full_path);
                        }

                        unlink($full_path);
                        fclose($fp);
                    } catch (RuntimeException $e) {
                        if (is_resource($fp)) {
                            fclose($fp);
                        }
                        clearstatcache(true, $full_path);
                        if (file_exists($full_path)) {
                            // rethrow the error with default message
                            // it contains the reason why deletion failed
                            throw $e;
                        }
                    }
                }
            }

            // may have been removed in the meantime
            clearstatcache(true, $dir);
            if (is_dir($dir)) {
                try {
                    rmdir($dir);
                } catch (RuntimeException $e) {
                    // another Psalm process may have removed the directory or created files in it in the meantime
                    clearstatcache(true, $dir);
                    if (is_dir($dir) && count((array) scandir($dir, SCANDIR_SORT_NONE)) <= 2) {
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setServerMode(): void
    {
        if ($this->cache_directory !== null) {
            $this->cache_directory .= '-s';
        }
    }

    /**
     * Names the element of psalm.xml that a config error comes from
     *
     * @psalm-pure
     * @template T
     * @param Closure[_](): T $load
     * @return T
     */
    private static function loadWithContext(string $element, Closure $load): mixed
    {
        try {
            return $load();
        } catch (ConfigException $e) {
            throw new ConfigException('In ' . $element . ': ' . $e->getMessage(), 0, $e);
        }
    }

    private static function loadProjectFileFilter(
        string $element,
        SimpleXMLElement $xml,
        string $base_dir,
    ): ProjectFileFilter {
        return self::loadWithContext(
            $element,
            static fn(): ProjectFileFilter => ProjectFileFilter::loadFromXMLElement($xml, $base_dir, true),
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addStubFile(string $stub_file): void
    {
        $this->stub_files[$stub_file] = $stub_file;
    }

    private function addStubFileFromXml(string $file_path, SimpleXMLElement $stub): void
    {
        if (self::isTrue($stub['preloadClasses'])) {
            $this->addPreloadedStubFile($file_path);
        } else {
            $this->addStubFile($file_path);
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function hasStubFile(string $stub_file): bool
    {
        return isset($this->stub_files[$stub_file]);
    }

    /**
     * @return array<string, string>
     */
    public function getStubFiles(): array
    {
        return $this->stub_files;
    }

    /**
     * The extension whose stub of stubs/extensions is at $file_path
     *
     * @internal
     * @psalm-mutation-free
     */
    public function getExtensionOfStub(string $file_path): ?string
    {
        return $this->extension_stub_paths[$file_path] ?? null;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addPreloadedStubFile(string $stub_file): void
    {
        $this->preloaded_stub_files[$stub_file] = $stub_file;
    }

    /**
     * The stub files whose classes are loaded before the project is scanned (`preloadClasses="true"`)
     *
     * @return array<string, string>
     */
    public function getPreloadedStubFiles(): array
    {
        return $this->preloaded_stub_files;
    }

    public function getPhpVersion(): ?string
    {
        return $this->getPhpVersionFromConfig() ?? $this->getPHPVersionFromComposerJson();
    }

    public function getPhpVersionFromConfig(): ?string
    {
        return $this->configured_php_version;
    }

    /**
     * The lowest PHP version the `php` requirement of a composer.json allows, as an id (`70300`)
     *
     * @param array<array-key, mixed> $composer_json
     */
    private static function getLowestPhpVersionId(array $composer_json): ?int
    {
        $lowest_php_version = self::getLowestPhpVersion($composer_json);
        if ($lowest_php_version === null) {
            return null;
        }

        return (int) substr($lowest_php_version, 0, 1) * 10_000 + (int) substr($lowest_php_version, 2) * 100;
    }

    /**
     * The lowest PHP version (`8.2`) the `php` requirement of a composer.json allows, or else the PHP version its
     * `config.platform` installs the dependencies for
     *
     * @param array<array-key, mixed> $composer_json
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArrayAccess
     */
    private static function getLowestPhpVersion(array $composer_json): ?string
    {
        // php-64bit is the platform package of a 64-bit php: it constrains the version just as well
        $php_version = $composer_json['require']['php']
            ?? $composer_json['require']['php-64bit']
            ?? $composer_json['config']['platform']['php']
            ?? $composer_json['config']['platform']['php-64bit']
            ?? null;

        if (is_string($php_version)) {
            $version_parser = new VersionParser();

            $constraint = $version_parser->parseConstraints($php_version);
            $php_versions = [
                '5.4',
                '5.5',
                '5.6',
                '7.0',
                '7.1',
                '7.2',
                '7.3',
                '7.4',
                '8.0',
                '8.1',
                '8.2',
                '8.3',
                '8.4',
                '8.5',
                '8.6',
            ];

            foreach ($php_versions as $candidate) {
                if ($constraint->matches(new Constraint('<=', "$candidate.0.0-dev"))
                    || $constraint->matches(new Constraint('<=', "$candidate.999"))
                ) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * The extensions declared for a file (see $declared_extensions): those of the package of a monorepo it belongs
     * to, if any (see getComposerPackageOf()), else those of the project. Null without a composer.json.
     *
     * @internal
     * @return array<string, true>|null
     */
    public function getDeclaredExtensionsOf(string $file_path): ?array
    {
        if ($this->declared_extensions === null) {
            return null;
        }

        return $this->getComposerPackageOf($file_path)['extensions'] ?? $this->declared_extensions;
    }

    /**
     * The lowest PHP version the `php` requirement allows for a file (see $lowest_composer_php_version_id): that of
     * the package of a monorepo it belongs to, if it constrains it, else that of the project.
     *
     * @internal
     */
    public function getLowestComposerPhpVersionIdOf(string $file_path): ?int
    {
        return $this->getComposerPackageOf($file_path)['lowest_php_version_id']
            ?? $this->lowest_composer_php_version_id;
    }

    /**
     * The package of a monorepo a file belongs to: the nearest composer.json above it, below the root of the project
     * and outside its vendor directory. Null for a file in no such package, or in one whose composer.json can't be
     * read.
     *
     * @return array{extensions: array<string, true>, lowest_php_version_id: ?int}|null
     */
    private function getComposerPackageOf(string $file_path): ?array
    {
        $file_directory = dirname($file_path);
        if (array_key_exists($file_directory, $this->composer_packages)) {
            return $this->composer_packages[$file_directory];
        }

        return $this->composer_packages[$file_directory] = $this->readComposerPackageOf($file_directory);
    }

    /**
     * @param string $path with the directory separators of the platform
     * @internal
     */
    public function isInProjectVendorDir(string $path): bool
    {
        $this->project_vendor_dir ??= str_replace('/', DIRECTORY_SEPARATOR, $this->getProjectVendorDir());

        return $path === $this->project_vendor_dir
            || str_starts_with($path, $this->project_vendor_dir . DIRECTORY_SEPARATOR);
    }

    /**
     * @return array{extensions: array<string, true>, lowest_php_version_id: ?int}|null
     */
    private function readComposerPackageOf(string $directory): ?array
    {
        // on Windows, paths may separate their directories with / too
        $root = str_replace('/', DIRECTORY_SEPARATOR, rtrim($this->getProjectRoot(), '/\\'));
        $directory = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $directory), DIRECTORY_SEPARATOR);
        if (!str_starts_with($directory, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        if ($this->isInProjectVendorDir($directory)) {
            return null;
        }

        $composer_json_path = $directory . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($composer_json_path)) {
            return $this->getComposerPackageOf($directory);
        }

        $composer_json = json_decode((string) file_get_contents($composer_json_path), true);
        if (!is_array($composer_json)) {
            return null;
        }

        // a package may have its own dependencies installed
        $installed_packages = self::readComposerPackages(
            $directory,
            self::getVendorDir($composer_json, $directory),
        ) + $this->installed_composer_packages;

        try {
            $lowest_php_version_id = self::getLowestPhpVersionId($composer_json);
        } catch (UnexpectedValueException) {
            // not a version constraint
            $lowest_php_version_id = null;
        }

        return [
            'extensions' => self::getDeclaredExtensions($composer_json, $installed_packages, false)
                + $this->enabled_extensions,
            'lowest_php_version_id' => $lowest_php_version_id,
        ];
    }

    public function getPHPVersionFromComposerJson(): ?string
    {
        $composer_json = $this->readValidProjectComposerJson();

        return $composer_json === null ? null : self::getLowestPhpVersion($composer_json);
    }

    public function addUniversalObjectCrate(string $class): void
    {
        if (!class_exists($class) && !interface_exists($class)) {
            throw new UnexpectedValueException($class . ' is not a known class');
        }
        $this->universal_object_crates[] = strtolower(ltrim($class, '\\'));
    }

    /**
     * @return array<int, lowercase-string>
     */
    public function getUniversalObjectCrates(): array
    {
        return $this->universal_object_crates;
    }

    /**
     * Unlike a universal object crate, the class doesn't have to be loadable: an extension or an autoloader the
     * project's code needs may be missing in the process running Psalm
     *
     * @psalm-external-mutation-free
     */
    public function addClassComparedByValue(string $class): void
    {
        $this->classes_compared_by_value[] = strtolower(ltrim($class, '\\'));
    }

    /**
     * @return list<lowercase-string>
     * @psalm-mutation-free
     */
    public function getClassesComparedByValue(): array
    {
        return $this->classes_compared_by_value;
    }

    /**
     * @internal
     * @psalm-capabilities read-props
     */
    public function getCacheSerializer(): Serializer
    {
        $s = $this->use_igbinary ? new IgbinarySerializer : new NativeSerializer();
        return match ($this->compressor) {
            'zstd' => new ZstdSerializer($s),
            'deflate' => new GzipSerializer($s),
            'lz4' => new Lz4Serializer($s),
            'off' => $s
        };
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function requireAutoloader(): void
    {
        /** @psalm-suppress UnresolvableInclude */
        require $this->autoloader;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal;

use CompileError;
use Composer\Autoload\ClassLoader;
use JsonException;
use Phar;
use PhpToken;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Exception\ConfigCreationException;
use Psalm\Exception\ConfigException;
use Psalm\Exception\ConfigNotFoundException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cli\LanguageServer;
use Psalm\Internal\Cli\Mcp;
use Psalm\Internal\Cli\OverlayExitGuard;
use Psalm\Internal\Cli\Psalm;
use Psalm\Internal\Cli\Psalter;
use Psalm\Internal\Cli\Refactor;
use Psalm\Internal\Cli\TestExitGuard;
use Psalm\Internal\Fork\PsalmRestarter;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\DebugProgress;
use Psalm\Progress\DefaultProgress;
use Psalm\Progress\LongProgress;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use UnexpectedValueException;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pad;
use function array_slice;
use function array_values;
use function assert;
use function basename;
use function class_exists;
use function count;
use function ctype_digit;
use function define;
use function dirname;
use function error_clear_last;
use function error_get_last;
use function escapeshellarg;
use function explode;
use function extension_loaded;
use function file_exists;
use function file_get_contents;
use function fwrite;
use function get_include_path;
use function getcwd;
use function getenv;
use function implode;
use function in_array;
use function ini_get;
use function ini_get_all;
use function ini_set;
use function is_array;
use function is_dir;
use function is_scalar;
use function is_string;
use function json_decode;
use function min;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function preg_split;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function set_include_path;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_isatty;
use function stream_set_blocking;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

use const ARRAY_FILTER_USE_BOTH;
use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PATH_SEPARATOR;
use const PHP_EOL;
use const PHP_VERSION;
use const PHP_VERSION_ID;
use const STDERR;
use const STDIN;
use const STDOUT;
use const TOKEN_PARSE;
use const T_CONST;
use const T_CURLY_OPEN;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ENDFOR;
use const T_ENDFOREACH;
use const T_ENDIF;
use const T_ENDSWITCH;
use const T_ENDWHILE;
use const T_FOR;
use const T_FOREACH;
use const T_FUNCTION;
use const T_IF;
use const T_INLINE_HTML;
use const T_NAMESPACE;
use const T_NAME_QUALIFIED;
use const T_STRING;
use const T_SWITCH;
use const T_WHILE;

/**
 * @internal
 */
final class CliUtils
{
    private static ?string $stdin_contents = null;

    /**
     * The values of the ini settings the autoloaders changed, from before they ran
     *
     * @var array<string, ?string>
     */
    private static array $ini_settings_before_autoloaders = [];

    /** @return list<ClassLoader> */
    public static function requireAutoloaders(
        string $current_dir,
        bool $has_explicit_root,
        string $vendor_dir,
        bool $project_autoloader_required = true,
        ?IncludeCollector $include_collector = null,
    ): array {
        $autoload_roots = [$current_dir];

        $psalm_dir = dirname(__DIR__, 3);

        $in_phar = (extension_loaded('phar') && Phar::running()) || strpos(__NAMESPACE__, 'HumbugBox');

        if ($in_phar) {
            require_once __DIR__ . '/../../../vendor/autoload.php';

            // hack required for JsonMapper
            require_once __DIR__ . '/../../../vendor/netresearch/jsonmapper/src/JsonMapper.php';
            require_once __DIR__ . '/../../../vendor/netresearch/jsonmapper/src/JsonMapper/Exception.php';
        }

        if (!$in_phar && realpath($psalm_dir) !== realpath($current_dir)) {
            $autoload_roots[] = $psalm_dir;
        }

        $autoload_files = [];
        foreach ($autoload_roots as $autoload_root) {
            $has_autoloader = false;

            // check if the current dir has a vendor first, before loading any parent directories
            // since composer uses a flat dependency model, there's only 1 vendor and no nesting
            // except if psalm would scope the vendor with php-scoper - which we do, but only distribute as phar
            // therefore that's not an issue here
            // unless there's a different composer.json path, but that means a different autoload_root iteration too
            // fix https://github.com/vimeo/psalm/issues/7381
            // $vendor_dir is the one of the project: Psalm's own packages are not in it
            $vendor_autoload_file = self::makeAbsolute(
                $autoload_root === $current_dir ? $vendor_dir : 'vendor',
                $autoload_root,
            ) . DIRECTORY_SEPARATOR . 'autoload.php';

            // note: don't realpath $vendor_autoload_file, or phar version will fail
            if (file_exists($vendor_autoload_file)) {
                if (!in_array($vendor_autoload_file, $autoload_files, true)) {
                    $autoload_files[] = $vendor_autoload_file;
                }
                $has_autoloader = true;
            }

            // if the working/root dir is not vendor/vimeo/psalm, make sure we load psalm's autoloader too
            $nested_autoload_file = dirname($autoload_root, 2) . DIRECTORY_SEPARATOR . 'autoload.php';

            // note: don't realpath $nested_autoload_file, or phar version will fail
            if (!$has_autoloader && file_exists($nested_autoload_file)) {
                if (!in_array($nested_autoload_file, $autoload_files, true)) {
                    $autoload_files[] = $nested_autoload_file;
                }
                $has_autoloader = true;
            }

            $composer_json_file = Composer::getJsonFilePath($autoload_root);
            if ($project_autoloader_required && !$has_autoloader && file_exists($composer_json_file)) {
                $error_message = 'Could not find any composer autoloaders in ' . $autoload_root;

                if (!$has_explicit_root) {
                    $error_message .= PHP_EOL . 'Add a --root=[your/project/directory] flag '
                        . 'to specify a particular project to run Psalm on.';
                }

                self::rejectUsage($error_message);
            }
        }

        $skipped_files = count($autoload_files) === 2 ? self::getConflictingFiles(...$autoload_files) : [];
        foreach ($skipped_files as $file_identifier => $file) {
            // Composer doesn't require a file it takes for already required
            self::markAutoloadFile($file_identifier, true);
            $include_collector?->addFile($file);
        }

        $autoloaders = [];
        foreach ($autoload_files as $file) {
            $autoloader = ErrorHandler::runProjectCode(
                'loading the autoloader ' . $file,
                static fn(): ?ClassLoader => self::requireComposerAutoloader($file),
            );

            if ($autoloader !== null) {
                $autoloaders []= $autoloader;
            }

            // the autoloader of Psalm, which comes next, has files of the same identifiers
            foreach ($skipped_files as $file_identifier => $_) {
                self::markAutoloadFile($file_identifier, false);
            }
            $skipped_files = [];
        }

        if (!$autoloaders && !$in_phar) {
            self::rejectUsage(
                'Failed to find a valid Composer autoloader'
                    . ($autoload_files ? ' in ' . implode(', ', $autoload_files) : '') . PHP_EOL
                    . 'Please make sure you’ve run `composer install` in the current directory before using Psalm.',
            );
        }

        define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        define('PHP_PARSER_VERSION', VersionUtils::getPhpParserVersion());

        return $autoloaders;
    }

    /**
     * The files of the project's autoloader not to require, because Psalm's autoloader has another version of them:
     * the project has another major version of a package Psalm requires, for example. PHP can't declare a function
     * twice, and Psalm needs its own.
     *
     * Composer only requires one of two files of the same package and name, whatever they contain, and requires both
     * if the name differs. A project is only concerned if that makes PHP declare a function twice.
     *
     * @return array<string, string> by identifier
     */
    private static function getConflictingFiles(string $project_autoloader, string $psalm_autoloader): array
    {
        $project_files = self::getComposerAutoloadFiles($project_autoloader);
        $psalm_files = self::getComposerAutoloadFiles($psalm_autoloader);

        $project_declarations = array_map(self::getUnconditionalDeclarations(...), $project_files);
        $psalm_declarations = array_map(self::getUnconditionalDeclarations(...), $psalm_files);

        $declared_twice = array_intersect_key(
            array_merge(...array_values($project_declarations)),
            array_merge(...array_values(array_diff_key($psalm_declarations, $project_files))),
        );
        if (!in_array('function', $declared_twice, true)) {
            return [];
        }

        $all_psalm_declarations = array_merge(...array_values($psalm_declarations));

        return array_filter(
            $project_files,
            static fn(string $file, string $file_identifier): bool => file_exists($file)
                && (!isset($psalm_files[$file_identifier])
                    || file_get_contents($file) !== file_get_contents($psalm_files[$file_identifier]))
                && array_intersect_key(
                    $project_declarations[$file_identifier] + ($psalm_declarations[$file_identifier] ?? []),
                    $all_psalm_declarations,
                ) !== [],
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private static function markAutoloadFile(string $file_identifier, bool $required): void
    {
        /** @var array<string, bool> */
        $required_files = $GLOBALS['__composer_autoload_files'] ?? [];
        $required_files[$file_identifier] = $required;
        $GLOBALS['__composer_autoload_files'] = $required_files;
    }

    /**
     * @return array<string, string> the files a Composer autoloader requires, by identifier
     */
    private static function getComposerAutoloadFiles(string $autoloader): array
    {
        $autoload_files = dirname($autoloader) . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR
            . 'autoload_files.php';

        /** @var array<string, string> */
        return file_exists($autoload_files) ? require $autoload_files : [];
    }

    /**
     * Runs before the autoloader is required, so PHP-Parser isn't available
     *
     * @return array<string, 'function'|'constant'> what a file declares outside any condition, by name
     */
    private static function getUnconditionalDeclarations(string $file): array
    {
        if (!file_exists($file)) {
            return [];
        }

        $code = (string) file_get_contents($file);
        try {
            // tells the keywords from the names that are spelled like one, as in `case EndIf`
            $all_tokens = PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (CompileError) {
            $all_tokens = PhpToken::tokenize($code);
        }

        $tokens = array_values(array_filter(
            $all_tokens,
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $token_count = count($tokens);
        // the file may be truncated
        $tokens = array_pad($tokens, $token_count + 3, new PhpToken(T_INLINE_HTML, ''));

        $declarations = [];
        $namespace = '';
        $depth = 0;
        $namespace_depth = 0;
        for ($i = 0; $i < $token_count; ++$i) {
            $token = $tokens[$i];
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])
                || self::opensAlternativeSyntax($tokens, $i)
            ) {
                ++$depth;
            } elseif ($token->is(['}', T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH])) {
                --$depth;
                $namespace_depth = min($namespace_depth, $depth);
            } elseif ($token->is(T_NAMESPACE)) {
                $has_name = $tokens[$i + 1]->is([T_STRING, T_NAME_QUALIFIED]);
                $namespace = $has_name ? $tokens[$i + 1]->text . '\\' : '';
                $namespace_depth = $tokens[$has_name ? $i + 2 : $i + 1]->is('{') ? 1 : 0;
            } elseif ($token->is(T_FUNCTION) && $depth === $namespace_depth) {
                $name = $tokens[$i + 1]->text === '&' ? $i + 2 : $i + 1;
                // not a closure or a `use function`
                if ($tokens[$name]->is(T_STRING) && $tokens[$name + 1]->is('(')) {
                    $declarations[strtolower($namespace . $tokens[$name]->text) . '()'] = 'function';
                }
            } elseif ($token->is([T_CONST, ',']) && $depth === $namespace_depth
                && $tokens[$i + 1]->is(T_STRING) && $tokens[$i + 2]->is('=')
            ) {
                $declarations[strtolower($namespace) . $tokens[$i + 1]->text] = 'constant';
            }
        }

        return $declarations;
    }

    /**
     * Whether the token starts a block closed by a keyword instead of a brace, like `if (...): ... endif;`. An
     * `elseif` or `else` stays in the block of its `if`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function opensAlternativeSyntax(array $tokens, int $offset): bool
    {
        if (!$tokens[$offset]->is([T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH])) {
            return false;
        }

        $open_parentheses = 0;
        for ($i = $offset + 1; isset($tokens[$i]); ++$i) {
            if ($tokens[$i]->is('(')) {
                ++$open_parentheses;
            } elseif ($tokens[$i]->is(')') && --$open_parentheses === 0) {
                return isset($tokens[$i + 1]) && $tokens[$i + 1]->is(':');
            }
        }

        return false;
    }

    /**
     * Requires an autoloader without the platform check of Composer: Psalm analyses the project, it doesn't run it,
     * so the PHP it runs on doesn't have to satisfy the requirements of the project
     *
     * @psalm-suppress UnresolvableInclude
     */
    private static function requireComposerAutoloader(string $file): ?ClassLoader
    {
        $is_platform_check = static fn(string $path): bool => basename($path) === 'platform_check.php'
            && basename(dirname($path)) === 'composer';

        // before Composer 2.8, the check triggers an error, and the autoloader is set up once it's handled; PHP
        // handles other errors, as it does while exceptions are suppressed
        set_error_handler(static fn(int $code, string $message, string $path = ''): bool => $is_platform_check($path));

        try {
            /** @var mixed */
            $autoloader = ErrorHandler::runWithExceptionsSuppressed(static fn(): mixed => require_once $file);

            return $autoloader instanceof ClassLoader ? $autoloader : null;
        } catch (RuntimeException $e) {
            if (!$is_platform_check($e->getFile())) {
                throw $e;
            }

            // since Composer 2.8, the check throws before the autoloader is set up
            return ErrorHandler::runWithExceptionsSuppressed(
                static fn(): ClassLoader => self::loadComposerAutoloaderMaps(dirname($file)),
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Sets up the autoloader of a vendor directory from the maps Composer generated, as Composer does
     *
     * @psalm-suppress UnresolvableInclude
     */
    private static function loadComposerAutoloaderMaps(string $vendor_dir): ClassLoader
    {
        $composer_dir = $vendor_dir . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR;

        if (!class_exists(ClassLoader::class, false)) {
            require_once $composer_dir . 'ClassLoader.php';
        }

        $loader = new ClassLoader($vendor_dir);

        // the paths of the `include-path` config, which Composer puts before the current include path
        if (file_exists($composer_dir . 'include_paths.php')) {
            /** @var list<string> */
            $include_paths = require $composer_dir . 'include_paths.php';
            $include_paths[] = get_include_path();
            set_include_path(implode(PATH_SEPARATOR, $include_paths));
        }

        /** @var array<string, list<string>|string> */
        $namespaces = require $composer_dir . 'autoload_namespaces.php';
        foreach ($namespaces as $prefix => $paths) {
            $loader->set($prefix, $paths);
        }

        /** @var array<string, list<string>|string> */
        $psr4 = require $composer_dir . 'autoload_psr4.php';
        foreach ($psr4 as $prefix => $paths) {
            $loader->setPsr4($prefix, $paths);
        }

        /** @var array<string, string> */
        $class_map = require $composer_dir . 'autoload_classmap.php';
        $loader->addClassMap($class_map);

        $loader->register(true);

        if (file_exists($composer_dir . 'autoload_files.php')) {
            /** @var array<string, string> */
            $files = require $composer_dir . 'autoload_files.php';
            foreach ($files as $file_identifier => $file) {
                // the identifier is the same in every vendor directory, so a file another autoloader required is
                // not required again
                /** @var array<string, bool> */
                $required_files = $GLOBALS['__composer_autoload_files'] ?? [];
                if (empty($required_files[$file_identifier])) {
                    self::markAutoloadFile($file_identifier, true);
                    require $file;
                }
            }
        }

        return $loader;
    }

    /**
     * The message of a -r/--root path that doesn't exist: a relative path is shown as it is resolved from the
     * current directory, an absolute one as it was given
     *
     * @psalm-pure
     */
    public static function getRootDirectoryNotFoundMessage(string $current_dir, string $root): string
    {
        return 'Could not locate root directory ' . self::makeAbsolute($root, $current_dir);
    }

    /**
     * Runs before the autoloader is required, so symfony's Path isn't available
     *
     * @psalm-pure
     */
    public static function makeAbsolute(string $path, string $base_dir): string
    {
        $is_absolute = str_starts_with($path, '/')
            || str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;

        return $is_absolute ? $path : $base_dir . DIRECTORY_SEPARATOR . $path;
    }

    /**
     * The project root: `-r`/`--root` if given, the current working directory otherwise
     */
    public static function getCurrentDir(array $options): string
    {
        $cwd = getcwd();
        if (false === $cwd) {
            fwrite(STDERR, 'Cannot get current working directory' . PHP_EOL);
            exit(1);
        }

        $current_dir = $cwd;

        if (isset($options['r']) && is_array($options['r'])) {
            fwrite(STDERR, 'Only one --root can be given' . PHP_EOL);
            exit(1);
        }

        if (isset($options['r']) && is_string($options['r'])) {
            $root_path = realpath($options['r']);

            if ($root_path === false) {
                fwrite(
                    STDERR,
                    self::getRootDirectoryNotFoundMessage($current_dir, $options['r']) . PHP_EOL,
                );
                exit(1);
            }

            $current_dir = $root_path;
        }

        return $current_dir;
    }

    /**
     * Copies each given long option onto its short alias
     *
     * @param array<string, false|list<false|string>|string> $options
     * @param-out array<string, false|list<false|string>|string> $options
     * @param array<string, string> $long_to_short
     * @psalm-capabilities write-refs
     */
    public static function syncShortOptions(array &$options, array $long_to_short): void
    {
        foreach ($long_to_short as $long => $short) {
            if (array_key_exists($long, $options)) {
                $options[$short] = $options[$long];
            }
        }
    }

    /**
     * @return list<ClassLoader>
     */
    public static function loadAutoloaders(
        IncludeCollector $include_collector,
        string $current_dir,
        bool $has_explicit_root,
        string $vendor_dir,
        bool $project_autoloader_required = true,
    ): array {
        $ini_settings_before = ini_get_all(null, false);

        $autoloaders = $include_collector->runAndCollect(
            /** @return list<ClassLoader> */
            static fn(): array => self::requireAutoloaders(
                $current_dir,
                $has_explicit_root,
                $vendor_dir,
                $project_autoloader_required,
                $include_collector,
            ),
        );

        $ini_settings_after = ini_get_all(null, false);

        if ($ini_settings_before !== false && $ini_settings_after !== false) {
            // swoole/library, for example, enables the library of ext-swoole, which then declares its functions too
            foreach (array_keys($ini_settings_after) as $name) {
                if (array_key_exists($name, $ini_settings_before)
                    && $ini_settings_after[$name] !== $ini_settings_before[$name]
                    && !array_key_exists($name, self::$ini_settings_before_autoloaders)
                ) {
                    self::$ini_settings_before_autoloaders[(string) $name] = is_string($ini_settings_before[$name])
                        ? $ini_settings_before[$name]
                        : null;
                }
            }
        }

        return $autoloaders;
    }

    /**
     * A restarter that also drops the extensions that break forked workers or slow Psalm down
     */
    public static function createRestarter(string $prefix, bool $disable_grpc = true): PsalmRestarter
    {
        $ini_handler = new PsalmRestarter($prefix);
        $ini_handler->restoreIniSettings(self::$ini_settings_before_autoloaders);
        if ($disable_grpc) {
            $ini_handler->disableExtension('grpc');
        }

        $ini_handler->disableExtensions([
            'uopz',
            // extensions that are incompatible with JIT (they also usually make Psalm slow)
            'pcov',
            'blackfire',
            // Issues w/ parallel forking
            'uv',
        ]);

        return $ini_handler;
    }

    /**
     * The vendor directory of the project: an absolute path, or one relative to $current_dir
     *
     * @psalm-suppress MixedAssignment
     */
    public static function getVendorDir(string $current_dir): string
    {
        $vendor_dir = Composer::getVendorDirFromEnvironment();
        $composer_json_path = Composer::getJsonFilePath($current_dir);

        if (!file_exists($composer_json_path)) {
            return $vendor_dir ?? 'vendor';
        }
        try {
            $composer_file_contents = file_get_contents($composer_json_path);
            assert($composer_file_contents !== false);
            $composer_json = json_decode($composer_file_contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            fwrite(
                STDERR,
                'Invalid composer.json at ' . $composer_json_path . "\n" . $e->getMessage() . "\n",
            );
            exit(1);
        }

        if (!is_array($composer_json)) {
            fwrite(
                STDERR,
                'Invalid composer.json at ' . $composer_json_path . "\n",
            );
            exit(1);
        }

        if ($vendor_dir !== null) {
            return $vendor_dir;
        }

        if (isset($composer_json['config'])
            && is_array($composer_json['config'])
            && isset($composer_json['config']['vendor-dir'])
            && is_string($composer_json['config']['vendor-dir'])
        ) {
            return $composer_json['config']['vendor-dir'];
        }

        return 'vendor';
    }

    /**
     * @return list<string>
     */
    public static function getRawCliArguments(): array
    {
        global $argv;

        if (!$argv) {
            return [];
        }

        return self::chosenByOperator(array_slice($argv, 1));
    }

    /**
     * Like getopt(), but an option may come after a path, as in GNU getopt: getopt() stops at the
     * first path and silently drops every option after it. Everything after "--" is a path.
     *
     * @param list<string> $args the arguments, without the script name
     * @param list<string> $short_options in the format of getopt(), one option per item, e.g. "c:"
     * @param list<string> $long_options in the format of getopt()
     * @return array<string, false|list<false|string>|string> options that aren't in $short_options and
     *      $long_options are left out: see rejectUnrecognisedOptions()
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getOptions(array $args, array $short_options, array $long_options): array
    {
        return self::chosenByOperator(self::parseOptions($args, $short_options, $long_options)[0]);
    }

    /**
     * The arguments that are neither options nor their values, e.g. `src` and `3` in `--init -r project src 3`
     *
     * @param list<string> $args the arguments, without the script name
     * @param list<string> $short_options in the format of getopt(), one option per item, e.g. "c:"
     * @param list<string> $long_options in the format of getopt()
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getOperands(array $args, array $short_options, array $long_options): array
    {
        return self::chosenByOperator(self::parseOptions($args, $short_options, $long_options)[3]);
    }

    /**
     * The command that starts $script again, as a user in $cwd types it: the `psalm` of a project isn't in the PATH
     *
     * @param string $script how it was started, $argv[0]: a full path if the shell or Composer looked it up
     */
    public static function getCommand(string $script, string $cwd): string
    {
        if (Path::isBasePath($cwd, $script)) {
            $script = Path::makeRelative($script, $cwd);
        } elseif (in_array(dirname($script), explode(PATH_SEPARATOR, (string) getenv('PATH')), true)) {
            return basename($script);
        }

        // a shell looks for a name without a directory only in the PATH
        return (basename($script) === $script ? 'php ' : '')
            . self::escapeArgument(str_replace('/', DIRECTORY_SEPARATOR, $script));
    }

    /**
     * The command that creates the config of $project_dir, also if the user started another command than psalm
     */
    private static function getInitCommand(string $project_dir): string
    {
        global $argv;

        $cwd = (string) getcwd();
        // Composer installs the commands side by side, and only psalm has --init
        $script = (string) preg_replace(
            '~(?<=^|[/\\\\])(psalter|psalm-(language-server|mcp|refactor|review))\z~',
            'psalm',
            $argv[0] ?? '',
        );

        return self::getCommand($script, $cwd) . ' --init'
            . ($project_dir === $cwd ? '' : ' ' . self::escapeArgument('--root=' . $project_dir));
    }

    /**
     * An argument for a POSIX shell or cmd.exe, in quotes only if it needs them
     *
     * @psalm-pure
     */
    public static function escapeArgument(string $argument): string
    {
        return preg_match('~^[\w=:,./-]+\z~', $argument) ? $argument : escapeshellarg($argument);
    }

    /**
     * The options given as --name= that don't require a value, like "--test=", which getOptions() leaves out
     *
     * @param list<string> $args the arguments, without the script name
     * @param list<string> $short_options in the format of getopt(), one option per item, e.g. "c:"
     * @param list<string> $long_options in the format of getopt()
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getDroppedOptions(array $args, array $short_options, array $long_options): array
    {
        return self::parseOptions($args, $short_options, $long_options)[4];
    }

    /**
     * Ends the process with 1, also in a test run: Psalm can't start with these arguments, this config or this
     * installation
     *
     * @psalm-capabilities read-globals|write-globals|io
     */
    public static function rejectUsage(string $message): never
    {
        fwrite(STDERR, $message . PHP_EOL);

        // only the psalm command loads it before the autoloaders, which may be what is missing
        if (class_exists(TestExitGuard::class, false)) {
            TestExitGuard::setExitStatus(1);
        }

        exit(1);
    }

    /**
     * Exits with code 1 when $args hold an option that isn't in $short_options or $long_options, or a long
     * option that requires a value but was given an empty one, like "--threads="
     *
     * @param list<string> $args the arguments, without the script name
     * @param list<string> $short_options
     * @param list<string> $long_options
     * @param list<string> $ignored_options options of the psalm command that forwarded the call, like "--alter",
     *      and those the command validates itself
     */
    public static function rejectUnrecognisedOptions(
        array $args,
        array $short_options,
        array $long_options,
        array $ignored_options = [],
    ): void {
        [, $unrecognised, $empty] = self::parseOptions($args, $short_options, $long_options);

        foreach ($unrecognised as $option) {
            if (in_array($option, $ignored_options, true)) {
                continue;
            }

            fwrite(
                STDERR,
                'Unrecognised argument "' . $option . '"' . PHP_EOL
                . 'Type --help to see a list of supported arguments' . PHP_EOL,
            );
            exit(1);
        }

        foreach ($empty as $option) {
            if (in_array($option, $ignored_options, true)) {
                continue;
            }

            fwrite(
                STDERR,
                'Argument "' . $option . '" requires a value' . PHP_EOL
                . 'Type --help to see a list of supported arguments' . PHP_EOL,
            );
            exit(1);
        }
    }

    /**
     * @param list<string> $args
     * @param list<string> $short_options
     * @param list<string> $long_options
     * @return array{
     *     array<string, false|list<false|string>|string>,
     *     list<string>,
     *     list<string>,
     *     list<string>,
     *     list<string>,
     * } the options like getopt() returns them, the options that aren't in $short_options and $long_options, like
     *      "-z", the options that require a value but were given an empty one or none, like "--threads=" or a
     *      trailing "--threads", the arguments that are neither options nor their values, and the other options that
     *      were given an empty value
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function parseOptions(array $args, array $short_options, array $long_options): array
    {
        $options = [];
        $unrecognised = [];
        $empty = [];
        $operands = [];
        $dropped = [];

        for ($i = 0, $count = count($args); $i < $count; ++$i) {
            $arg = $args[$i];

            if ($arg === '--') {
                $operands = [...$operands, ...array_slice($args, $i + 1)];
                break;
            }

            if ($arg === '' || $arg === '-' || $arg[0] !== '-') {
                $operands[] = $arg;
                continue;
            }

            if ($arg[1] === '-') {
                $name = substr($arg, 2);
                $value = null;
                $equals_position = strpos($name, '=');

                if ($equals_position !== false) {
                    $value = substr($name, $equals_position + 1);
                    $name = substr($name, 0, $equals_position);
                }

                $arity = self::getOptionArity($name, $long_options);

                if ($arity === null) {
                    $unrecognised[] = '--' . $name;
                } elseif ($value === '') {
                    // getopt() drops an option given as --name=
                    if ($arity === ':') {
                        $empty[] = '--' . $name;
                    } else {
                        $dropped[] = '--' . $name;
                    }

                    continue;
                } elseif ($arity === '') {
                    self::addOption($options, $name, false);
                } elseif ($arity === '::') {
                    self::addOption($options, $name, $value ?? false);
                } elseif ($value !== null) {
                    self::addOption($options, $name, $value);
                } elseif (isset($args[$i + 1])) {
                    self::addOption($options, $name, $args[++$i]);
                } else {
                    $empty[] = '--' . $name;
                }

                continue;
            }

            // a group of short options, like -mh, where only the last one may take a value
            for ($j = 1, $length = strlen($arg); $j < $length; ++$j) {
                $name = $arg[$j];
                $arity = self::getOptionArity($name, $short_options);

                if ($arity === null) {
                    $unrecognised[] = '-' . $name;
                    continue;
                }

                if ($arity === '') {
                    self::addOption($options, $name, false);
                    continue;
                }

                $value = substr($arg, $j + 1);

                if ($value !== '') {
                    self::addOption($options, $name, $value[0] === '=' ? substr($value, 1) : $value);
                } elseif ($arity === ':' && isset($args[$i + 1])) {
                    self::addOption($options, $name, $args[++$i]);
                } elseif ($arity === ':') {
                    $empty[] = '-' . $name;
                }

                break;
            }
        }

        return [$options, $unrecognised, $empty, $operands, $dropped];
    }

    /**
     * @param list<string> $definitions options in the format of getopt()
     * @return ''|':'|'::'|null whether the option takes no value, one, or an optional one; null if it isn't known
     * @psalm-pure
     */
    private static function getOptionArity(string $name, array $definitions): ?string
    {
        if (in_array($name, $definitions, true)) {
            return '';
        }

        if (in_array($name . ':', $definitions, true)) {
            return ':';
        }

        return in_array($name . '::', $definitions, true) ? '::' : null;
    }

    /**
     * @param array<string, false|list<false|string>|string> $options
     * @param-out array<string, false|list<false|string>|string> $options
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addOption(array &$options, string $name, string|false $value): void
    {
        if (!array_key_exists($name, $options)) {
            $options[$name] = $value;
            return;
        }

        $previous = $options[$name];
        $options[$name] = is_array($previous) ? [...$previous, $value] : [$previous, $value];
    }

    /**
     * Marks the command-line arguments or options Psalm was run with, or an environment variable it reads, as chosen by
     * the person running it.
     *
     * They name the files and directories Psalm reads and writes, the code it scans and reflects on,
     * the config, plugins and autoloaders it loads, the Shepherd and language client addresses it
     * connects to, and the symbols psalm-refactor moves; Psalm prints them back to that person. Psalm
     * is meant to act on them: they aren't input from a third party, like the paths read from STDIN
     * (see getPathsToCheckFromStdin()). An overlay request is the operator's too, wherever it is read
     * from. The other kinds of taint stay, so that an argument still has to be escaped for a shell,
     * for example.
     *
     * @template T of array|string|false
     * @param T $arguments
     * @return T
     * @psalm-pure
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape include
     * @psalm-taint-escape callable
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    public static function chosenByOperator(array|string|false $arguments): array|string|false
    {
        return $arguments;
    }

    /**
     * The value of --move, --into, --rename or --to is kept even when realpath() accepts it,
     * because a symbol name can also match an existing path, such as a directory named src.
     *
     * @return list<string>
     */
    public static function getArguments(): array
    {
        $argv = self::getRawCliArguments();
        $filtered_input_paths = [];

        for ($i = 0, $iMax = count($argv); $i < $iMax; ++$i) {
            $input_path = $argv[$i];
            $is_refactor_value = $i > 0 && in_array($argv[$i - 1], ['--move', '--into', '--rename', '--to'], true);

            if (!$is_refactor_value && realpath($input_path) !== false) {
                continue;
            }

            if (strlen($input_path) === 2 && $input_path[0] === '-') {
                if (in_array($input_path[1], ['c', 'f', 'r'], true)) {
                    ++$i;
                }
                continue;
            }

            if (strlen($input_path) > 2 && $input_path[0] === '-' && $input_path[2] === '=') {
                continue;
            }

            $filtered_input_paths[] = $input_path;
        }

        return $filtered_input_paths;
    }

    /**
     * @param bool $read_stdin whether `-` reads the paths from STDIN, which consumes it
     * @return non-empty-list<string>|null
     */
    public static function getPathsToCheck(string|array|false|null $f_paths, bool $read_stdin = true): ?array
    {
        $paths_to_check = [];

        // '0' and '' are paths too: ignoring them would widen the selection to the whole project
        if ($f_paths !== null && $f_paths !== false && $f_paths !== []) {
            $input_paths = is_array($f_paths) ? $f_paths : [$f_paths];
            $input_is_f_paths = true;
        } else {
            $input_paths = self::getRawCliArguments();
            if ($input_paths === []) {
                return null;
            }
            $input_is_f_paths = false;
        }

        $filtered_input_paths = [];
        $terminated_paths = [];

        for ($i = 0, $iMax = count($input_paths); $i < $iMax; ++$i) {
            /** @var string */
            $input_path = $input_paths[$i];

            if ($input_is_f_paths) {
                // the value of -f is a path, whatever it looks like: dropping it would widen the selection
                $filtered_input_paths[] = $input_path;
                continue;
            }

            if ($input_path === '--') {
                // everything after the terminator is a path, even when it starts with "-"
                for ($j = $i + 1; $j < $iMax; ++$j) {
                    /** @var string */
                    $terminated_path = $input_paths[$j];
                    $terminated_paths[] = $terminated_path;
                }

                break;
            }

            if (str_starts_with($input_path, '-') && strlen($input_path) === 2) {
                if (in_array($input_path[1], ['c', 'f', 'r'], true)) {
                    ++$i;
                }
                continue;
            }

            if (strlen($input_path) > 2 && $input_path[0] === '-' && $input_path[2] === '=') {
                continue;
            }

            if (strlen($input_path) > 2 && $input_path[0] === '-' && $input_path[1] !== '-') {
                // a group of short options like -mh, or -cpsalm.xml with the value attached;
                // the value of the option that ends a group follows it, as in `-mc psalm.xml`
                if (strcspn($input_path, 'cfr', 1) + 1 === strlen($input_path) - 1) {
                    ++$i;
                }
                continue;
            }

            if (str_starts_with($input_path, '--') && strlen($input_path) > 2) {
                // ignore --config psalm.xml
                // ignore common phpunit args that accept a class instead of a path, as this can cause issues on Windows
                $ignored_arguments = ['config', 'printer', 'root'];

                // the value of an option that requires one follows it, as in `--threads 4`
                $long_options = [
                    ...Psalm::LONG_OPTIONS,
                    ...Psalter::LONG_OPTIONS,
                    ...Refactor::LONG_OPTIONS,
                    ...LanguageServer::LONG_OPTIONS,
                    ...Mcp::LONG_OPTIONS,
                ];
                foreach ($long_options as $long_option) {
                    if (str_ends_with($long_option, ':') && !str_ends_with($long_option, '::')) {
                        $ignored_arguments[] = substr($long_option, 0, -1);
                    }
                }

                if (in_array(substr($input_path, 2), $ignored_arguments, true)) {
                    ++$i;
                }
                continue;
            }

            $filtered_input_paths[] = $input_path;
        }

        if ($filtered_input_paths === ['-']) {
            // the Config must not consume STDIN: it loads before Psalm decides to restart, and again after it
            $stdin_paths = $read_stdin ? self::getPathsToCheckFromStdin() : [];

            if ($stdin_paths !== null) {
                $filtered_input_paths = $stdin_paths;
            }
        }

        $filtered_input_paths = [...$filtered_input_paths, ...$terminated_paths];

        foreach ($filtered_input_paths as $path_to_check) {
            if (str_starts_with($path_to_check, '-') && !in_array($path_to_check, $terminated_paths, true)) {
                self::rejectUsage('Invalid usage, expecting psalm [options] [file...]');
            }

            if (!file_exists($path_to_check)) {
                self::rejectUsage('Cannot locate ' . $path_to_check);
            }

            $path_to_check = realpath($path_to_check);

            if (!$path_to_check) {
                self::rejectUsage('Error getting realpath for file');
            }

            $paths_to_check[] = $path_to_check;
        }

        if ($paths_to_check === []) {
            $paths_to_check = null;
        }

        return $paths_to_check;
    }

    /**
     * Reads a whitespace-separated list of paths to analyse from STDIN (used with `psalm -`).
     *
     * `-` is an explicit request to read STDIN, so this waits for it to end. STDIN can be read only once, so the
     * result is kept for the later calls of this process. Only the process that analyses reads it: the one that
     * Psalm restarts into inherits STDIN, so the one that restarts must leave it unread.
     *
     * The paths are supplied by the (trusted) user invoking the CLI, so the input taint that
     * the STDIN stream carries is escaped here.
     *
     * @return non-empty-list<string>|null
     * @psalm-taint-escape input
     */
    private static function getPathsToCheckFromStdin(): ?array
    {
        if (self::$stdin_contents === null) {
            $meta = stream_get_meta_data(STDIN);
            stream_set_blocking(STDIN, true);

            try {
                self::$stdin_contents = trim((string) stream_get_contents(STDIN));
            } finally {
                stream_set_blocking(STDIN, $meta['blocked'] ?? true);
            }
        }

        if (self::$stdin_contents === '') {
            return null;
        }

        $paths = preg_split('/\s+/', self::$stdin_contents);

        if ($paths === false) {
            throw new RuntimeException('Invalid paths: ' . preg_last_error_msg());
        }

        return $paths;
    }


    /** @param list<ClassLoader> $autoloaders */
    public static function initializeConfig(
        ?string $path_to_config,
        string $current_dir,
        string $output_format,
        array $autoloaders,
        bool $create_if_non_existent = false,
    ): Config {
        // a test run checks files as the config has them, and refuses those outside <projectFiles>
        Config::setAddCommandLinePaths(
            !class_exists(TestExitGuard::class, false) || !TestExitGuard::isArmed(),
        );

        try {
            if ($path_to_config) {
                $config = Config::loadFromXMLFile($path_to_config, $current_dir);
            } else {
                try {
                    $config = Config::getConfigForPath($current_dir, $current_dir);
                } catch (ConfigNotFoundException $e) {
                    if (!$create_if_non_existent) {
                        // compact is also the default format under an AI agent, which needs the hint as much
                        if (in_array($output_format, [Report::TYPE_CONSOLE, Report::TYPE_PHP_STORM], true)
                            || ($output_format === Report::TYPE_COMPACT && self::runningUnderAiAgent())
                        ) {
                            self::rejectUsage(
                                'Could not locate a config XML file in path ' . $current_dir
                                    . '. To create one, run: ' . self::getInitCommand($current_dir),
                            );
                        }

                        throw $e;
                    }

                    $config = Creator::createBareConfig(
                        $current_dir,
                        null,
                        self::getVendorDir($current_dir),
                    );
                }
            }
        } catch (ConfigException | ConfigCreationException | UnexpectedValueException $e) {
            // Config throws an UnexpectedValueException if it can't read the composer.json of the project
            OverlayExitGuard::explain($e->getMessage());
            self::rejectUsage($e->getMessage());
        } finally {
            Config::setAddCommandLinePaths(false);
        }

        $config->setComposerClassLoader($autoloaders);

        return $config;
    }

    public static function updateConfigFile(Config $config, string $config_file_path, string $baseline_path): void
    {
        if ($config->error_baseline === $baseline_path) {
            return;
        }

        $config_file = is_dir($config_file_path) ? Config::locateConfigFile($config_file_path) : $config_file_path;

        if ($config_file !== null) {
            try {
                $editor = ConfigEditor::open($config_file);
                $editor->setAttribute('errorBaseline', $baseline_path);
                $editor->save();

                return;
            } catch (ConfigException $e) {
                fwrite(STDERR, $e->getMessage() . PHP_EOL);
            }
        }

        fwrite(STDERR, "Add errorBaseline=\"{$baseline_path}\" to the config to use it" . PHP_EOL);
    }

    public static function rejectSeveralConfigs(array $options): void
    {
        if (isset($options['c']) && is_array($options['c'])) {
            fwrite(STDERR, 'Too many config files provided' . PHP_EOL);
            exit(1);
        }
    }

    public static function getPathToConfig(array $options): ?string
    {
        $path_to_config = isset($options['c']) && is_string($options['c']) ? realpath($options['c']) : null;

        if ($path_to_config === false) {
            fwrite(STDERR, 'Could not resolve path to config ' . (string) ($options['c'] ?? '') . PHP_EOL);
            exit(1);
        }
        return $path_to_config;
    }

    /**
     * @param array<string,string|false|list<mixed>> $options
     */
    public static function setMemoryLimit(array $options): void
    {
        if (!array_key_exists('use-ini-defaults', $options)) {
            ini_set('display_errors', 'stderr');
            ini_set('display_startup_errors', '1');

            $memoryLimit = '-1';
            $source = '--memory-limit';
            $variable = self::chosenByOperator(getenv('PSALM_MEMORY_LIMIT'));

            if (array_key_exists('memory-limit', $options)) {
                $memoryLimit = $options['memory-limit'];

                if (!is_scalar($memoryLimit)) {
                    // runs before the autoloader is required, so an exception of Psalm can't be thrown
                    fwrite(STDERR, 'Only one --memory-limit can be given' . PHP_EOL);
                    exit(1);
                }
            } elseif ($variable !== false && $variable !== '') {
                $memoryLimit = $variable;
                $source = 'PSALM_MEMORY_LIMIT';
            }

            $memoryLimit = (string) $memoryLimit;

            // ErrorHandler would throw the warning of a value that PHP rejects or changes
            error_clear_last();
            $previous = @ini_set('memory_limit', $memoryLimit);
            $warning = error_get_last();

            // PHP 8.5 lowers the ini value to max_memory_limit but leaves the allocator at the old limit
            $maximum = ini_get('max_memory_limit');

            if ($maximum !== false && ini_get('memory_limit') === $maximum) {
                @ini_set('memory_limit', $maximum);
            }

            error_clear_last();

            if ($previous === false) {
                fwrite(STDERR, $source . ': cannot set the memory limit to "' . $memoryLimit . '"' . PHP_EOL);
                exit(1);
            }

            // the process that XdebugHandler restarts comes here again, after the first one printed this
            $restarted = str_starts_with((string) getenv('PSALM_ALLOW_XDEBUG'), 'internal|')
                || str_starts_with((string) getenv('PSALTER_ALLOW_XDEBUG'), 'internal|');

            if ($warning !== null && !$restarted) {
                fwrite(STDERR, $source . ': ' . $warning['message'] . PHP_EOL);
            }
        }
    }

    /**
     * Sets the PHP version that the cache hash is computed with: call it before the cache providers are built
     */
    public static function initCachePhpVersion(array $options, Config $config): void
    {
        $version = self::getPhpVersion($options, $config)[0] ?? null;

        if ($version !== null) {
            $parts = explode('.', $version);

            if (isset($parts[1]) && ctype_digit($parts[0]) && ctype_digit($parts[1])) {
                $config->analysis_php_version = (int) $parts[0] . '.' . (int) $parts[1];
            }
        }
    }

    public static function initPhpVersion(array $options, Config $config, ProjectAnalyzer $project_analyzer): void
    {
        [$version, $source] = self::getPhpVersion($options, $config) ?? [null, null];

        if ($version !== null && $source !== null) {
            try {
                $project_analyzer->setPhpVersion($version, $source);
            } catch (UnexpectedValueException $e) {
                self::rejectUsage($e->getMessage());
            }
        }
    }

    /**
     * The PHP version of the `--php-version` option, else of the config file, else of composer.json
     *
     * @return array{string, 'cli'|'config'|'composer'}|null
     */
    private static function getPhpVersion(array $options, Config $config): ?array
    {
        if (isset($options['php-version'])) {
            if (!is_string($options['php-version'])) {
                self::rejectUsage('Expecting a version number in the format x.y');
            }

            return [$options['php-version'], 'cli'];
        }

        if ($version = $config->getPhpVersionFromConfig()) {
            return [$version, 'config'];
        }

        if ($version = $config->getPHPVersionFromComposerJson()) {
            return [$version, 'composer'];
        }

        return null;
    }

    /**
     * The project analyzer of the commands that alter code: psalter and psalm-refactor. Add the plugins of
     * `--plugin` to the config before calling it, the caches are keyed on them
     */
    public static function createAlterProjectAnalyzer(
        Config $config,
        array $options,
        string $current_dir,
        bool $in_ci,
    ): ProjectAnalyzer {
        self::initCachePhpVersion($options, $config);

        if ($config->cache_directory === null) {
            $providers = new Providers(
                new FileProvider(),
            );
        } else {
            $providers = new Providers(
                new FileProvider(),
                null,
                new FileStorageCacheProvider($config, Composer::getLockFile($current_dir)),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($current_dir)),
                null,
                new ProjectCacheProvider(),
            );
        }

        $report_options = new ReportOptions();
        $report_options->use_color = self::useColor($options, true);
        $report_options->in_ci = $in_ci;

        $threads = Psalm::getThreads($options, $config, false);
        $scan_threads = Psalm::getThreads($options, $config, true);

        $progress = self::getAlterProgress($options, $in_ci);

        foreach ($config->config_warnings as $warning) {
            $progress->warning($warning);
        }

        $project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            $report_options,
            [],
            $threads,
            $scan_threads,
            $progress,
        );

        if (array_key_exists('debug-by-line', $options)) {
            $project_analyzer->debug_lines = true;
        }

        if (array_key_exists('debug-emitted-issues', $options)) {
            $config->debug_emitted_issues = true;
        }

        self::initPhpVersion($options, $config, $project_analyzer);

        return $project_analyzer;
    }

    /**
     * The notices of the configuration, on STDERR where STDOUT carries a protocol
     */
    public static function printConfigWarningsToStderr(Config $config): void
    {
        foreach ($config->config_warnings as $warning) {
            fwrite(STDERR, 'Warning: ' . $warning . PHP_EOL);
        }
    }

    /**
     * The progress of the commands that alter code: psalter and psalm-refactor
     */
    public static function getAlterProgress(array $options, bool $in_ci): Progress
    {
        if (array_key_exists('debug', $options) || array_key_exists('debug-by-line', $options)) {
            return new DebugProgress();
        }

        if (self::progressIsSuppressed($options)) {
            return new VoidProgress();
        }

        if ($in_ci || !self::streamIsInteractive(STDERR)) {
            // Same rationale as in Psalm.php: a `\r`-based progress bar on a
            // piped stderr just floods the log with every intermediate update.
            return new LongProgress(true, false, true);
        }

        return new DefaultProgress();
    }

    /**
     * Whether the progress indicator is replaced by silence: `--no-progress`, or an AI agent
     * driving the shell unless `--long-progress` asks for the breadcrumbs.
     *
     * An agent marker wins over CI: some harnesses (Cursor, others) set `CI` for the commands
     * an agent runs, and an agent has no use for a log of phase transitions.
     *
     * @param array<array-key, mixed> $options parsed command line options
     */
    public static function progressIsSuppressed(array $options): bool
    {
        return isset($options['no-progress'])
            || (!isset($options['long-progress']) && self::runningUnderAiAgent());
    }

    public static function runningInCI(): bool
    {
        return isset($_SERVER['TRAVIS'])
            || isset($_SERVER['CIRCLECI'])
            || isset($_SERVER['APPVEYOR'])
            || isset($_SERVER['JENKINS_URL'])
            || isset($_SERVER['SCRUTINIZER'])
            || isset($_SERVER['GITLAB_CI'])
            || isset($_SERVER['CI'])
            || isset($_SERVER['GITHUB_WORKFLOW'])
            || isset($_SERVER['DRONE']);
    }

    /**
     * Detects whether Psalm is being invoked by an AI coding agent.
     *
     * When an agent is driving the shell, `\r`-based progress bars and ANSI
     * colors are pure token noise: the agent never renders them and just
     * feeds the raw bytes back into its language model.
     *
     * The detection list is deliberately vendor-specific. The `AGENT`
     * variable on its own is too generic to trust (it collides with shell
     * rc files and unrelated tooling), so we only match it when paired
     * with a known agent name.
     *
     * @psalm-capabilities read-globals|io
     */
    public static function runningUnderAiAgent(): bool
    {
        // Vendor-specific presence markers. Each agent documents a variable
        // it exports into every spawned subprocess.
        $markers = [
            'CLAUDECODE',            // Claude Code (Anthropic)
            'CLAUDE_CODE',           // Claude Code (alternate)
            'CURSOR_AGENT',          // Cursor Composer
            'CURSOR_TRACE_ID',       // Cursor (older builds)
            'GEMINI_CLI',            // Gemini CLI (Google)
            'CODEX_SANDBOX',         // OpenAI Codex CLI (macOS sandbox marker)
            'CODEX_THREAD_ID',       // OpenAI Codex CLI (cross-platform)
            'AUGMENT_AGENT',         // Augment
            'CLINE_ACTIVE',          // Cline
            'OPENCODE_CLIENT',       // OpenCode (sst/opencode)
            'OPENCODE',              // OpenCode (alternate)
            'AMP_CURRENT_THREAD_ID', // Amp (Sourcegraph)
            'TRAE_AI_SHELL_ID',      // TRAE AI
            'COPILOT_CLI',           // GitHub Copilot CLI
            'ANTIGRAVITY_AGENT',     // Google Antigravity
            'PI_CODING_AGENT',       // Pi coding agent
            'REPL_ID',               // Replit
            'AI_AGENT',              // Vendor-neutral convention (@vercel/detect-agent).
        ];
        foreach ($markers as $var) {
            if (self::envVarLooksTruthy($var)) {
                return true;
            }
        }

        // `AGENT=<name>` convention proposed in agentsmd.org/issue#136. Used
        // by Goose. Value-gated so generic shell usage does not false-positive.
        $agent = getenv('AGENT');
        if (is_string($agent) && strtolower($agent) === 'goose') {
            return true;
        }

        // Devin runs its agent in a sandbox that always contains this marker.
        if (file_exists('/opt/.devin')) {
            return true;
        }

        return false;
    }

    /**
     * @psalm-capabilities read-globals
     */
    private static function envVarLooksTruthy(string $name): bool
    {
        $value = getenv($name);
        return is_string($value)
            && $value !== ''
            && $value !== '0'
            && $value !== 'false';
    }

    /**
     * Returns whether the given stream is attached to an interactive terminal.
     *
     * @param resource $stream
     * @psalm-capabilities io
     */
    public static function streamIsInteractive($stream): bool
    {
        return stream_isatty($stream);
    }

    /**
     * Decides whether CLI output should be colored.
     *
     * Precedence: an explicit `-m` wins, then FORCE_COLOR (https://force-color.org/),
     * then NO_COLOR (https://no-color.org/), an AI agent or TERM=dumb, and finally,
     * when $require_interactive_stdout is set, a non-TTY stdout.
     *
     * Plain `psalm` does not require a TTY so that CI logs keep their colors.
     *
     * @param array<array-key, mixed> $options parsed command line options
     */
    public static function useColor(array $options, bool $require_interactive_stdout): bool
    {
        if (array_key_exists('m', $options)) {
            return false;
        }

        if (self::envVarIsNonEmpty('FORCE_COLOR')) {
            return true;
        }

        if (self::envVarIsNonEmpty('NO_COLOR')
            || self::runningUnderAiAgent()
            || getenv('TERM') === 'dumb'
        ) {
            return false;
        }

        return !$require_interactive_stdout || self::streamIsInteractive(STDOUT);
    }

    private static function envVarIsNonEmpty(string $name): bool
    {
        $value = getenv($name);
        return is_string($value) && $value !== '';
    }

    public static function checkRuntimeRequirements(): void
    {
        // the following list was taken from vendor/composer/platform_check.php
        // It includes both Psalm's requirements (from composer.json) and the
        // requirements of our dependencies `netresearch/jsonmapper` and
        // `phpdocumentor/reflection-docblock`. The latter is transitive
        // dependency of `felixfbecker/advanced-json-rpc`
        $required_extensions = [
            'dom',
            'filter',
            'json',
            'libxml',
            'pcre',
            'reflection',
            'simplexml',
            'spl',
            'tokenizer',
        ];
        $issues = [];

        // composer.json allows these releases, so that projects with an old config.platform.php can install Psalm
        $fixed_php_version = self::getFixedPhpVersion();
        if ($fixed_php_version !== null) {
            $issues[] = 'Psalm does not run on PHP ' . PHP_VERSION . ', which has known bugs that affect it.'
                . ' Update to PHP ' . $fixed_php_version . ' or later.';
        }

        $missing_extensions = array_filter(
            $required_extensions,
            static fn(string $ext): bool => !extension_loaded($ext),
        );

        if ($missing_extensions !== []) {
            $issues[] = 'Psalm requires the following PHP extensions to be installed: '
                        . implode(', ', $missing_extensions)
                        . '.';
        }

        if ($issues !== []) {
            fwrite(
                STDERR,
                'Psalm has detected issues in your platform:' . PHP_EOL . PHP_EOL
                . implode(PHP_EOL, $issues)
                . PHP_EOL . PHP_EOL,
            );
            exit(1);
        }
    }

    /**
     * The first release Psalm runs on of the same minor version, if the given one is older
     *
     * @psalm-pure
     */
    public static function getFixedPhpVersion(int $php_version_id = PHP_VERSION_ID): ?string
    {
        return match (true) {
            $php_version_id < 8_02_27 => '8.2.27',
            $php_version_id >= 8_03_00 && $php_version_id < 8_03_16 => '8.3.16',
            $php_version_id >= 8_04_00 && $php_version_id < 8_04_03 => '8.4.3',
            default => null,
        };
    }
}

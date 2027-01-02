<?php

declare(strict_types=1);

namespace Psalm\Internal\Incremental;

use Psalm\Storage\ClassConstantStorage;
use Psalm\Type\Atomic;
use Psalm\Type\MutableUnion;
use Psalm\Type\Union;

use function array_keys;
use function array_reverse;
use function dirname;
use function strtolower;

/**
 * What the analysis of the current file reads about the rest of the code, for `--diff` to know when its result still
 * holds. Each read is recorded, whether it finds something or not: a file that asked for a class that doesn't exist is
 * analysed again once it does.
 *
 * What an analysis memoizes for the next files must either be recorded again when they read it, or be forgotten in
 * ResultCache::forgetMemos().
 *
 * @internal
 */
final class ReadRecorder
{
    /** Whether the reads are recorded: the callers check it, as they are called very often */
    public static bool $enabled = false;

    /**
     * The class-likes whose storage was read, or that were looked up by name, in lowercase: use classLike(), except
     * where a call would cost too much
     *
     * @var array<string, true>
     */
    public static array $classlikes = [];

    /**
     * The files whose storage was read, by their path in lowercase
     *
     * @var array<string, true>
     */
    private static array $file_storages = [];

    /**
     * The files whose contents or statements were read
     *
     * @var array<string, true>
     */
    private static array $contents = [];

    /**
     * The types of storages the analysis of the file marked as checked
     *
     * @var list<Atomic|MutableUnion|Union>
     */
    private static array $checked_types = [];

    /**
     * The constants whose value the analysis of the file resolved, with the types they had before
     *
     * @var list<array{ClassConstantStorage, ?Union, ?Union}>
     */
    private static array $resolved_constants = [];

    /** @var array<string, true> */
    private static array $others = [];

    /** @psalm-capabilities write-globals */
    public static function start(): void
    {
        self::$enabled = true;
        self::$classlikes = [];
        self::$file_storages = [];
        self::$contents = [];
        self::$others = [];
    }

    /**
     * @return list<string> the keys of what was read (see Fingerprints)
     * @psalm-capabilities write-props|read-globals|write-globals
     * @psalm-suppress InaccessibleProperty only what the analysis of the file memoised is undone
     */
    public static function stop(): array
    {
        self::$enabled = false;

        foreach (self::$checked_types as $type) {
            $type->checked = false;
        }

        self::$checked_types = [];

        // the last first, as one may have been resolved twice
        foreach (array_reverse(self::$resolved_constants) as [$storage, $type, $inferred_type]) {
            $storage->type = $type;
            $storage->inferred_type = $inferred_type;
        }

        self::$resolved_constants = [];

        $keys = array_keys(self::$others);

        foreach (self::$classlikes as $name_lc => $_) {
            $keys[] = Fingerprints::CLASSLIKE . $name_lc;
        }

        foreach (self::$file_storages as $file_path_lc => $_) {
            $keys[] = Fingerprints::FILE_STORAGE . $file_path_lc;
        }

        foreach (self::$contents as $file_path => $_) {
            $keys[] = Fingerprints::CONTENTS . $file_path;
        }

        self::$classlikes = [];
        self::$file_storages = [];
        self::$contents = [];
        self::$others = [];

        return $keys;
    }

    /**
     * Recording a read changes no result, so this and the methods below are typed as writing no more than references,
     * which code of any purity may call.
     *
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty
     */
    private static function note(string $key): void
    {
        if (self::$enabled) {
            self::$others[$key] = true;
        }
    }

    /**
     * The storage of the class-like, or what is known of its name
     *
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty see note()
     */
    public static function classLike(string $name_lc): void
    {
        if (self::$enabled) {
            self::$classlikes[$name_lc] = true;
        }
    }

    /**
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty see note()
     */
    public static function fileStorage(string $file_path_lc): void
    {
        if (self::$enabled) {
            self::$file_storages[$file_path_lc] = true;
        }
    }

    /**
     * The contents or the statements of the file
     *
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty see note()
     */
    public static function contents(string $file_path): void
    {
        if (self::$enabled) {
            self::$contents[$file_path] = true;
        }
    }

    /**
     * The value of the constant is about to be resolved: the next file reading it has to read what it names too
     *
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty see note()
     */
    public static function resolvedConstant(ClassConstantStorage $storage): void
    {
        if (self::$enabled) {
            self::$resolved_constants[] = [$storage, $storage->type, $storage->inferred_type];
        }
    }

    /**
     * The type was marked as checked: the next file reading it has to read the classes in it too
     *
     * @psalm-capabilities write-refs
     * @psalm-suppress ImpureStaticProperty see note()
     */
    public static function checkedType(Atomic|MutableUnion|Union $type): void
    {
        if (self::$enabled) {
            self::$checked_types[] = $type;
        }
    }

    /**
     * The casing of the name is checked against the declaration
     *
     * @psalm-capabilities write-refs
     */
    public static function casing(string $name): void
    {
        self::note(Fingerprints::CASING . $name);
    }

    /**
     * The class-likes that extend, implement or use this one
     *
     * @psalm-capabilities write-refs
     */
    public static function descendants(string $class): void
    {
        self::note(Fingerprints::DESCENDANTS . strtolower($class));
    }

    /**
     * The classes using the trait, also through other traits
     *
     * @psalm-capabilities write-refs
     */
    public static function traitUsers(string $trait): void
    {
        self::note(Fingerprints::TRAIT_USERS . strtolower($trait));
    }

    /**
     * The name of the global constant this one names, whose namespace may be in another case, if any is declared
     *
     * @psalm-capabilities write-refs
     */
    public static function constantName(string $name): void
    {
        self::note(Fingerprints::CONSTANT_NAME . $name);
    }

    /**
     * What the code scanned gives the constructor of the class
     *
     * @psalm-capabilities write-refs
     */
    public static function constructorCalls(string $class): void
    {
        self::note(Fingerprints::CONSTRUCTOR_CALLS . strtolower($class));
    }

    /**
     * How the methods of the class start the strings they return or give (see StringStartScanner)
     *
     * @psalm-capabilities write-refs
     */
    public static function stringStarts(string $class): void
    {
        self::note(Fingerprints::STRING_STARTS . strtolower($class));
    }

    /**
     * A function known in every file
     *
     * @psalm-capabilities write-refs
     */
    public static function globalFunction(string $function_id): void
    {
        self::note(Fingerprints::GLOBAL_FUNCTION . strtolower($function_id));
    }

    /** @psalm-capabilities write-refs */
    public static function closures(string $file_path): void
    {
        self::note(Fingerprints::CLOSURES . $file_path);
    }

    /**
     * A constant known in every file
     *
     * @psalm-capabilities write-refs
     */
    public static function globalConstant(string $const_name): void
    {
        self::note(Fingerprints::GLOBAL_CONSTANT . $const_name);
    }

    /** @psalm-capabilities write-refs */
    public static function allGlobalConstants(): void
    {
        self::note(Fingerprints::ALL_GLOBAL_CONSTANTS);
    }

    /**
     * The files including this one
     *
     * @psalm-capabilities write-refs
     */
    public static function includers(string $file_path): void
    {
        self::note(Fingerprints::INCLUDERS . strtolower($file_path));
    }

    /**
     * Whether something is at the path
     *
     * @psalm-capabilities write-refs
     */
    public static function path(string $path): void
    {
        self::note(Fingerprints::PATH . $path);
    }

    /**
     * The lower bound of a type template
     *
     * @psalm-capabilities write-refs
     */
    public static function templateLowerBound(string $defining_id, string $template_name): void
    {
        self::note(Fingerprints::TEMPLATE_LOWER_BOUND . $defining_id . ' ' . $template_name);
    }

    /**
     * What the composer.json of the package the file belongs to declares
     *
     * @psalm-capabilities write-refs
     */
    public static function composerPackage(string $file_path): void
    {
        self::note(Fingerprints::COMPOSER_PACKAGE . dirname($file_path));
    }

    /**
     * What every file declares: its functions, constants, class aliases and global variables
     *
     * @psalm-capabilities write-refs
     */
    public static function allFiles(): void
    {
        self::note(Fingerprints::ALL_FILES);
    }

    /** @psalm-capabilities write-refs */
    public static function allClassLikes(): void
    {
        self::note(Fingerprints::ALL_CLASSLIKES);
    }
}

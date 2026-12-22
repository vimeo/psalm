<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use JsonException;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Type\Union;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function get_defined_constants;
use function get_defined_functions;
use function get_included_files;
use function getenv;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function str_contains;
use function strrpos;
use function strtolower;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * The functions and constants of an overlaid file that the process defines already: Composer loaded the file as it is
 * on disk (`autoload.files`). What the scan of the file declares and the scan of its overlay no longer does must not
 * be taken from the process.
 *
 * @psalm-type Declarations = array{
 *     functions: array<string, true>,
 *     classlikes: array<string, true>,
 *     constants: array<string, string>
 * } the constants with their types
 * @psalm-type Removed = array{functions: list<string>, constants: list<string>, changed_constants: list<string>}
 * @internal
 */
final class RuntimeDeclarations
{
    /** What a fresh process forgets: the declarations the overlay pass found removed, as JSON */
    public const REMOVED_ENV = 'PSALM_OVERLAY_REMOVED';

    public const NOTHING = ['functions' => [], 'constants' => [], 'changed_constants' => []];

    /**
     * What the scans of the files this process loaded declare: lowercase ids of named functions, class-likes with the
     * names class_alias() gives them, and constants
     *
     * @param list<string> $paths
     * @return array<string, Declarations> by path
     */
    public static function getDeclarations(Codebase $codebase, array $paths): array
    {
        $loaded = array_flip(get_included_files());
        $declarations = [];

        foreach ($paths as $path) {
            if (!isset($loaded[$path]) || !$codebase->file_storage_provider->has($path)) {
                continue;
            }

            $file_storage = $codebase->file_storage_provider->get($path);
            $declarations[$path] = [
                // the id of a closure has the path of the file
                'functions' => array_fill_keys(array_filter(
                    array_keys($file_storage->functions),
                    static fn(string $function): bool => !str_contains($function, ':'),
                ), true),
                'classlikes' => array_fill_keys($file_storage->classlikes_in_file, true)
                    + array_fill_keys(array_keys($file_storage->possible_class_aliases), true),
                'constants' => array_map(
                    static fn(Union $type): string => $type->getId(),
                    $file_storage->registered_constants,
                ),
            ];
        }

        return $declarations;
    }

    /**
     * The class_alias() calls of the files. The scan skips one behind `!class_exists()` if this process ran it.
     *
     * @param list<string> $paths
     * @return array<string, array{array<string, string>, array<string, true>}> path => those it ran, names of all
     */
    public static function getClassAliases(Codebase $codebase, array $paths): array
    {
        $aliases = [];
        foreach ($paths as $path) {
            if ($codebase->file_storage_provider->has($path)) {
                $file_storage = $codebase->file_storage_provider->get($path);
                $aliases[$path] = [$file_storage->classlike_aliases, $file_storage->possible_class_aliases];
            }
        }

        return $aliases;
    }

    /**
     * @param array<string, array{array<string, string>, array<string, true>}> $before see getClassAliases()
     * @param array<string, array{array<string, string>, array<string, true>}> $after
     * @throws OverlayFailure if this process ran a class_alias() that changes: PHP finds the class under that name
     */
    public static function requireSameClassAliases(array $before, array $after): void
    {
        foreach (array_intersect_key($before, array_flip(get_included_files())) as $path => $aliases) {
            if ($aliases !== ($after[$path] ?? null)) {
                throw new OverlayFailure(
                    OverlayFailure::UNSUPPORTED,
                    'The process loaded ' . $path . ', and a class_alias() in it cannot be undone',
                );
            }
        }
    }

    /**
     * What no loaded file declares any more, and the constants with another value. The new ints are among the removed
     * ones: an int-mask takes the int of the process, but nothing from a constant that is none.
     *
     * @param array<string, Declarations> $before of the overlaid files, see getDeclarations()
     * @param array<string, Declarations> $after of all files
     * @return Removed
     * @psalm-pure
     */
    public static function getRemoved(array $before, array $after): array
    {
        $functions = [];
        $constants = [];
        $changed_constants = [];
        foreach ($before as $path => $declarations) {
            $functions += $declarations['functions'];
            foreach ($declarations['constants'] as $constant => $type) {
                $new_type = $after[$path]['constants'][$constant] ?? null;
                if ($new_type === null || ($new_type !== $type && is_numeric($new_type))) {
                    $constants[] = $constant;
                } elseif ($new_type !== $type) {
                    $changed_constants[] = $constant;
                }
            }
        }
        foreach ($after as $declarations) {
            $functions = array_diff_key($functions, $declarations['functions']);
        }

        return [
            'functions' => array_keys($functions),
            'constants' => $constants,
            'changed_constants' => $changed_constants,
        ];
    }

    /**
     * Only what the process defines from its own code: what PHP and its extensions define stays
     *
     * @param Removed $removed
     */
    public static function forget(Config $config, array $removed): void
    {
        $user_functions = array_flip(get_defined_functions()['user']);
        $user_constants = get_defined_constants(true)['user'] ?? [];

        $config->forgetPredefined(
            array_values(array_filter(
                $removed['functions'],
                static fn(string $function): bool => isset($user_functions[$function]),
            )),
            array_values(array_filter(
                $removed['constants'],
                // a constant can be null
                static fn(string $constant): bool => array_key_exists($constant, $user_constants)
                    || array_key_exists(self::getRuntimeName($constant), $user_constants),
            )),
        );
    }

    /**
     * @param Removed $removed
     * @psalm-pure
     */
    public static function encode(array $removed): string
    {
        return json_encode($removed, JSON_THROW_ON_ERROR);
    }

    /**
     * What the process that started this one passed on
     *
     * @return Removed
     */
    public static function fromEnvironment(): array
    {
        $json = getenv(self::REMOVED_ENV);
        $removed = self::NOTHING;
        if (!is_string($json)) {
            return $removed;
        }

        try {
            /** @var mixed $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $removed;
        }

        foreach (array_keys(self::NOTHING) as $kind) {
            /** @var mixed $names */
            $names = is_array($data) ? $data[$kind] ?? [] : [];
            if (is_array($names)) {
                $removed[$kind] = array_values(array_filter($names, is_string(...)));
            }
        }

        return $removed;
    }

    /**
     * The name PHP gives a constant: its namespace in lowercase
     *
     * @psalm-pure
     */
    private static function getRuntimeName(string $constant): string
    {
        $separator = strrpos($constant, '\\');

        return $separator === false
            ? $constant
            : strtolower(substr($constant, 0, $separator)) . substr($constant, $separator);
    }
}

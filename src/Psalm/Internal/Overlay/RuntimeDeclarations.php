<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use JsonException;
use Psalm\Codebase;
use Psalm\Config;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_values;
use function get_defined_functions;
use function get_included_files;
use function getenv;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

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
 * @psalm-type Removed = array{functions: list<string>, constants: list<string>}
 * @internal
 */
final class RuntimeDeclarations
{
    /** What a fresh process forgets: the declarations the overlay pass found removed, as JSON */
    public const REMOVED_ENV = 'PSALM_OVERLAY_REMOVED';

    /**
     * What the scans of the files this process loaded declare: lowercase function ids, class-likes with the names
     * class_alias() gives them, and constants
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
            $constants = [];
            foreach ($codebase->getConstantsOfFile($file_storage) as $constant => $type) {
                // a function may define one of the file too
                $constants[$constant] = ($constants[$constant] ?? '') . $type->getId() . ';';
            }
            $declarations[$path] = [
                'functions' => array_fill_keys(array_keys($file_storage->functions), true),
                'classlikes' => array_fill_keys($file_storage->classlikes_in_file, true)
                    + array_fill_keys(array_keys($file_storage->possible_class_aliases), true),
                'constants' => $constants,
            ];
        }

        return $declarations;
    }

    /**
     * The class_alias() calls of the files. The scan skips one behind `!class_exists()` if this process ran it.
     *
     * @param list<string> $paths
     * @return array<string, array{array<string, string>, array<string, list<string>>}> path => those the scan ran, all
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
     * @param array<string, array{array<string, string>, array<string, list<string>>}> $before see getClassAliases()
     * @param array<string, array{array<string, string>, array<string, list<string>>}> $after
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
     * @param array<string, Declarations> $before see getDeclarations()
     * @param array<string, Declarations> $after
     * @return Removed
     * @psalm-pure
     */
    public static function getRemoved(array $before, array $after): array
    {
        [$functions, $constants] = self::merge($before);
        [$functions_after, $constants_after] = self::merge($after);

        return [
            'functions' => array_keys(array_diff_key($functions, $functions_after)),
            'constants' => array_keys(array_diff_key($constants, $constants_after)),
        ];
    }

    /**
     * @param array<string, Declarations> $declarations
     * @return array{array<string, true>, array<string, string>} the functions and the constants of all the files
     * @psalm-pure
     */
    private static function merge(array $declarations): array
    {
        $functions = [];
        $constants = [];
        foreach ($declarations as $file_declarations) {
            $functions += $file_declarations['functions'];
            $constants += $file_declarations['constants'];
        }

        return [$functions, $constants];
    }

    /**
     * Only what the process defines from its own code: what PHP and its extensions define stays
     *
     * @param Removed $removed
     */
    public static function forget(Config $config, array $removed): void
    {
        $user_functions = array_flip(get_defined_functions()['user']);

        $config->forgetPredefined(
            array_values(array_filter(
                $removed['functions'],
                static fn(string $function): bool => isset($user_functions[$function]),
            )),
            array_values(array_filter($removed['constants'], Config::isUserConstant(...))),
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
        $removed = ['functions' => [], 'constants' => []];
        if (!is_string($json)) {
            return $removed;
        }

        try {
            /** @var mixed $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $removed;
        }

        foreach (['functions', 'constants'] as $kind) {
            /** @var mixed $names */
            $names = is_array($data) ? $data[$kind] ?? [] : [];
            if (is_array($names)) {
                $removed[$kind] = array_values(array_filter($names, is_string(...)));
            }
        }

        return $removed;
    }
}

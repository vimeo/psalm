<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use JsonException;
use Psalm\Codebase;
use Psalm\Config;

use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_merge;
use function array_values;
use function defined;
use function get_defined_functions;
use function get_included_files;
use function getenv;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function realpath;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * The functions and constants of an overlaid file that the process defines already: Composer loaded the file as it is
 * on disk (`autoload.files`). What the scan of the file declares and the scan of its overlay no longer does must not
 * be taken from the process. Neither are the constants of the project's other loaded files, which can depend on it.
 *
 * @psalm-type Declarations = array{functions: array<string, true>, constants: array<string, true>}
 * @psalm-type Removed = array{functions: list<string>, constants: list<string>}
 * @internal
 */
final class RuntimeDeclarations
{
    /** What a fresh process forgets: the declarations the overlay pass found removed, as JSON */
    public const REMOVED_ENV = 'PSALM_OVERLAY_REMOVED';

    /**
     * What the scans of the files this process loaded declare: lowercase function ids and constant names
     *
     * @param list<string> $paths
     * @return Declarations
     */
    public static function getDeclarations(Codebase $codebase, array $paths): array
    {
        $loaded = array_flip(get_included_files());
        $declarations = ['functions' => [], 'constants' => []];

        foreach ($paths as $path) {
            if (!isset($loaded[$path]) || !$codebase->file_storage_provider->has($path)) {
                continue;
            }

            $file_storage = $codebase->file_storage_provider->get($path);
            foreach (array_keys($file_storage->functions) as $function_id) {
                $declarations['functions'][$function_id] = true;
            }
            foreach (array_keys($file_storage->constants) as $constant) {
                $declarations['constants'][$constant] = true;
            }
        }

        return $declarations;
    }

    /**
     * The class_alias() calls the scan of a file finds
     *
     * @param list<string> $paths
     * @return array<string, array<string, string>> path => alias => class-like
     */
    public static function getClassAliases(Codebase $codebase, array $paths): array
    {
        $aliases = [];
        foreach ($paths as $path) {
            $aliases[$path] = $codebase->file_storage_provider->has($path)
                ? $codebase->file_storage_provider->get($path)->classlike_aliases
                : [];
        }

        return $aliases;
    }

    /**
     * @param array<string, array<string, string>> $before see getClassAliases()
     * @param array<string, array<string, string>> $after
     * @throws OverlayFailure if this process ran a class_alias() that changes: PHP finds the class under that name
     */
    public static function requireSameClassAliases(array $before, array $after): void
    {
        foreach (array_intersect_key($before, array_flip(get_included_files())) as $path => $aliases) {
            if ($aliases !== $after[$path]) {
                throw new OverlayFailure(
                    OverlayFailure::UNSUPPORTED,
                    'The process loaded ' . $path . ', and a class_alias() in it cannot be undone',
                );
            }
        }
    }

    /**
     * @param Declarations $before
     * @param Declarations $after
     * @return Removed
     * @psalm-pure
     */
    public static function getRemoved(array $before, array $after): array
    {
        return [
            'functions' => array_keys(array_diff_key($before['functions'], $after['functions'])),
            'constants' => array_keys(array_diff_key($before['constants'], $after['constants'])),
        ];
    }

    /**
     * Before the autoloaded files are scanned: the process has the constants of the files on disk
     *
     * @param array<string, string> $overlays
     * @param array<string, list<string>> $constants see ReferenceIndex
     */
    public static function takeConstantsFromScan(Codebase $codebase, array $overlays, array $constants): void
    {
        $dependent_files = array_flip(self::getDependentFiles($codebase, $overlays));
        $dependent_constants = array_intersect_key($constants, $dependent_files);
        $other_constants = array_diff_key($constants, $dependent_constants);

        self::forget($codebase->config, ['functions' => [], 'constants' => array_values(array_diff(
            array_merge(...array_values($dependent_constants)),
            // a library that has the constant too defined it first
            ...array_values($other_constants),
        ))]);
    }

    /**
     * After the overlays are scanned
     *
     * @param array<string, string> $overlays
     * @throws OverlayFailure if a constant can have another value now, which only running the code tells
     */
    public static function requireKnownConstants(Codebase $codebase, array $overlays): void
    {
        foreach (self::getDependentFiles($codebase, $overlays) as $path) {
            foreach (self::getConstants($codebase, $path) as [$name, $is_known]) {
                // one that is not defined stays so, unless the overlay defines it
                if (!$is_known && (Config::isUserConstant($name) || (isset($overlays[$path]) && !defined($name)))) {
                    throw new OverlayFailure(
                        OverlayFailure::UNSUPPORTED,
                        'Only running ' . $path . ' tells the value of the constant ' . $name,
                    );
                }
            }
        }
    }

    /**
     * The constants a file defines, also in its functions and methods, and whether the scan knows their type or the
     * expression that gives it
     *
     * @return iterable<int, array{string, bool}>
     */
    public static function getConstants(Codebase $codebase, string $path): iterable
    {
        if (!$codebase->file_storage_provider->has($path)) {
            return;
        }

        $file_storage = $codebase->file_storage_provider->get($path);
        foreach ($file_storage->constants as $name => $type) {
            yield [$name, !$type->isMixed() || isset($file_storage->unresolved_constants[$name])];
        }

        $functions = array_values($file_storage->functions);
        foreach ($file_storage->classlikes_in_file as $class) {
            if ($codebase->classlike_storage_provider->has($class)) {
                $functions = [
                    ...$functions,
                    ...array_values($codebase->classlike_storage_provider->get($class)->methods),
                ];
            }
        }
        foreach ($functions as $function) {
            foreach ($function->defined_constants as $name => $type) {
                yield [$name, !$type->isMixed()];
            }
        }
    }

    /**
     * The files the autoloader loaded whose constants can depend on the overlays, none if it loaded no overlaid file.
     * Those of the vendor directory don't: Composer loads them first, and they don't call the code of the project.
     *
     * @param array<string, string> $overlays
     * @return list<string>
     */
    private static function getDependentFiles(Codebase $codebase, array $overlays): array
    {
        $autoloaded_files = $codebase->getAutoloadedFiles();
        if (!array_intersect_key($overlays, $autoloaded_files)) {
            return [];
        }

        $vendor_dir = $codebase->config->getProjectVendorDir();
        $real_vendor_dir = realpath($vendor_dir);
        $vendor_dir = ($real_vendor_dir !== false ? $real_vendor_dir : $vendor_dir) . DIRECTORY_SEPARATOR;

        return array_values(array_filter(
            $autoloaded_files,
            static fn(string $path): bool => isset($overlays[$path]) || !str_starts_with($path, $vendor_dir),
        ));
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

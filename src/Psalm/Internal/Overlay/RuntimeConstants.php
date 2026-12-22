<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Storage\FileStorage;
use Psalm\Type\Union;

use function array_change_key_case;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function defined;
use function implode;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function realpath;
use function str_starts_with;
use function strtolower;

use const DIRECTORY_SEPARATOR;

/**
 * The constants of the project that the process has because its autoloader loaded their files, as they are on disk.
 * The analysis takes the value of one whose type the scan can't tell from the process, and a file has the values that
 * the constants of other files had when it was scanned or run.
 *
 * @psalm-import-type Declarations from RuntimeDeclarations
 * @internal
 */
final class RuntimeConstants
{
    /** Where a storage fingerprint has the global constants, class constants and enum cases */
    private const CONSTANT_LEAF = '#^/(file/registered_|classlikes/[^/]+/)(?:constants|enum_cases)/([^/]+)#';

    /**
     * @param array<string, Declarations> $before what the overlaid files declared, see RuntimeDeclarations
     * @param array<string, Declarations> $after what all files the process loaded declare
     * @param array<string, array{mixed, mixed}> $signatures of the overlaid files, see Pass::applyOverlays()
     * @return list<string> the constants of other files made of one that changes: the process has their old values,
     *      the scan of a new process knows the new ones
     * @throws OverlayFailure if an overlay can change a value that only the process knows
     */
    public static function getDerived(
        Codebase $codebase,
        array $before,
        array $after,
        array $signatures,
    ): array {
        if (!$before) {
            return [];
        }

        foreach ($before as $path => $declarations) {
            $changed = array_diff_assoc($after[$path]['constants'], $declarations['constants']);
            $file_storage = $codebase->file_storage_provider->get($path);
            foreach (array_intersect_key($file_storage->registered_constants, $changed) as $constant => $type) {
                self::requireOneValue($file_storage, $constant, $type);
            }
        }

        $vendor_dir = realpath($codebase->config->getProjectVendorDir());
        $files = array_filter(
            $codebase->getAutoloadedFiles(),
            static fn(string $path): bool => $vendor_dir === false
                || !str_starts_with($path, $vendor_dir . DIRECTORY_SEPARATOR),
        );
        $after = array_intersect_key($after, $files);
        $contents = array_map($codebase->file_provider->getContents(...), array_intersect_key($files, $after));
        $words = array_map(self::getWords(...), $contents);

        $names = [];
        // word => the file that gives the constant another value
        $changed_constants = [];
        $reached = array_intersect_key($before, $files);
        foreach ($reached as $path => $declarations) {
            $names += self::getNames($declarations) + self::getNames($after[$path]);

            // class constants and enum cases, and the global constants the file no longer defines or did not before
            $changed = [];
            foreach (StorageFingerprint::getDifferences(...$signatures[$path]) as [$leaf, $kind]) {
                if (!preg_match(self::CONSTANT_LEAF, $leaf, $matches)) {
                    continue;
                }

                if ($kind === 'changed' && $matches[1] === 'file/registered_') {
                    $changed_constants += array_fill_keys(array_keys(self::getNameWords($matches[2])), $path);
                } else {
                    $changed += self::getNameWords($matches[2]);
                }
            }
            foreach (array_diff_key($words, [$path => true]) as $other_path => $other_words) {
                foreach (array_keys(array_intersect_key($changed, $other_words)) as $name) {
                    throw self::getFailure($other_path . ' uses ' . $name . ', which changes in ' . $path);
                }
            }
        }

        $derived = [];
        do {
            $count = count($changed_constants);
            foreach ($words as $path => $file_words) {
                if (!array_diff(array_intersect_key($changed_constants, $file_words), [$path])) {
                    continue;
                }

                $file_storage = $codebase->file_storage_provider->get($path);
                foreach ($file_storage->registered_constants as $constant => $type) {
                    $name = self::getNameWords($constant);
                    foreach (array_diff(array_intersect_key($changed_constants, $name), [$path]) as $other_path) {
                        throw self::getFailure($path . ' and ' . $other_path . ' define ' . $constant);
                    }
                    self::requireOneValue($file_storage, $constant, $type);
                    $derived[$constant] = true;
                    $changed_constants += array_fill_keys(array_keys($name), $path);
                }
            }
        } while ($count !== count($changed_constants));

        // the files whose code may use what the overlaid files declare, directly or through other files
        $words = array_map(static fn(array $file_words): array => array_change_key_case($file_words), $words);
        do {
            $count = count($reached);
            foreach (array_diff_key($words, $reached) as $path => $file_words) {
                $included_files = $codebase->file_storage_provider->get($path)->required_file_paths;
                if (array_intersect_key($file_words, $names)
                    || array_intersect_key($included_files, array_change_key_case($reached))
                ) {
                    $reached[$path] = true;
                    $names += self::getNames($after[$path]);
                }
            }
        } while ($count !== count($reached));

        foreach (array_keys(array_intersect_key($after, $reached)) as $path) {
            $file_storage = $codebase->file_storage_provider->get($path);
            foreach ($file_storage->registered_constants as $constant => $type) {
                if ($type->isMixed()
                    // not one of PHP; the code of a function may not have run
                    && (defined($constant)
                        ? Config::isUserConstant($constant)
                        : isset($file_storage->constants[$constant]))
                ) {
                    throw self::getFailure('only running ' . $path . ' tells the value of ' . $constant);
                }
            }
        }

        return array_keys($derived);
    }

    /**
     * @throws OverlayFailure if the scan can't tell which value the constant has: an `int-mask` of it takes the one of
     *      the process
     * @psalm-capabilities read-props
     */
    private static function requireOneValue(FileStorage $file_storage, string $constant, Union $type): void
    {
        if (count($type->getAtomicTypes()) !== 1
            || ($type->hasInt() && !$type->isSingleIntLiteral())
            || ($file_storage->declared_constants[CodeUseGraph::constantMemberId($constant)] ?? 1) > 1
        ) {
            throw self::getFailure('only running ' . $file_storage->file_path . ' tells the value of ' . $constant);
        }
    }

    /** @psalm-pure */
    private static function getFailure(string $reason): OverlayFailure
    {
        return new OverlayFailure(
            OverlayFailure::UNSUPPORTED,
            'Psalm has the constants of the files the autoloader loads as they are on disk: ' . $reason,
        );
    }

    /**
     * @param Declarations $declarations
     * @return array<string, true> the lowercase words of the names
     * @psalm-pure
     */
    private static function getNames(array $declarations): array
    {
        $names = array_keys($declarations['functions'] + $declarations['classlikes'] + $declarations['constants']);

        return self::getWords(strtolower(implode(' ', array_map(self::getShortName(...), $names))));
    }

    /** @psalm-pure */
    private static function getShortName(string $name): string
    {
        return (string) preg_replace('/^.*\\\\/', '', $name);
    }

    /**
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getNameWords(string $constant): array
    {
        return self::getWords(self::getShortName($constant));
    }

    /**
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getWords(string $code): array
    {
        preg_match_all('/[\w\x80-\xff]+/', $code, $matches);

        return array_fill_keys($matches[0] ?? [], true);
    }
}

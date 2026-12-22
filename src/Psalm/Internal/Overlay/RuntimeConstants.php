<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Codebase\CodeUseGraph;

use function array_change_key_case;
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
    /**
     * @param array<string, Declarations> $before what the overlaid files declared, see RuntimeDeclarations
     * @param array<string, Declarations> $after what all files the process loaded declare
     * @param array<string, array{mixed, mixed}> $signatures of the overlaid files, see Pass::applyOverlays()
     * @throws OverlayFailure if an overlay can change a value that comes from the process
     */
    public static function requireSameValues(
        Codebase $codebase,
        array $before,
        array $after,
        array $signatures,
    ): void {
        if (!$before) {
            return;
        }

        foreach ($before as $path => $declarations) {
            $changed = array_diff_assoc($after[$path]['constants'], $declarations['constants']);
            $file_storage = $codebase->file_storage_provider->get($path);
            foreach (array_intersect_key($file_storage->registered_constants, $changed) as $constant => $type) {
                if (count($type->getAtomicTypes()) !== 1
                    || ($file_storage->declared_constants[CodeUseGraph::constantMemberId($constant)] ?? 1) > 1
                ) {
                    throw self::getFailure('only running ' . $path . ' tells the value of ' . $constant);
                }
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

        $names = [];
        $reached = array_intersect_key($before, $files);
        foreach ($reached as $path => $declarations) {
            $names += self::getNames($declarations) + self::getNames($after[$path]);

            // global constants, class constants and enum cases
            $changed = [];
            foreach (StorageFingerprint::getDifferences(...$signatures[$path]) as [$leaf]) {
                if (preg_match('#/(?:\w*constants|enum_cases)/([^/]+)#', $leaf, $matches)) {
                    $changed += self::getWords(self::getShortName($matches[1]));
                }
            }
            foreach (array_diff_key($contents, [$path => true]) as $other_path => $other_contents) {
                foreach (array_keys(array_intersect_key($changed, self::getWords($other_contents))) as $name) {
                    throw self::getFailure($other_path . ' uses ' . $name . ', which changes in ' . $path);
                }
            }
        }

        // the files whose code may use what the overlaid files declare, directly or through other files
        $words = array_map(static fn(string $code): array => self::getWords(strtolower($code)), $contents);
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
    private static function getWords(string $code): array
    {
        preg_match_all('/[\w\x80-\xff]+/', $code, $matches);

        return array_fill_keys($matches[0] ?? [], true);
    }
}

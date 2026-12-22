<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Codebase;
use Psalm\Config;

use function array_combine;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;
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
     * @param array<string, array{mixed, mixed}> $signatures of the overlaid files, see Pass::applyOverlays()
     * @throws OverlayFailure if an overlay can change a value that comes from the process
     */
    public static function requireSameValues(Codebase $codebase, array $before, array $signatures): void
    {
        $vendor_dir = $codebase->config->getProjectVendorDir();
        $real_vendor_dir = realpath($vendor_dir);
        $vendor_dir = ($real_vendor_dir !== false ? $real_vendor_dir : $vendor_dir) . DIRECTORY_SEPARATOR;
        $files = array_filter(
            $codebase->getAutoloadedFiles(),
            static fn(string $path): bool => !str_starts_with($path, $vendor_dir),
        );
        $before = array_intersect_key($before, $files);
        if (!$before) {
            return;
        }

        $after = RuntimeDeclarations::getDeclarations($codebase, array_values($files));
        $words = array_map(
            static fn(string $path): array => self::getWords($codebase->file_provider->getContents($path)),
            $files,
        );

        $names = [];
        foreach ($before as $path => $declarations) {
            $names += self::getNames($declarations) + self::getNames($after[$path]);

            // global constants, class constants and enum cases
            $changed = [];
            foreach (StorageFingerprint::getDifferences(...$signatures[$path]) as [$leaf]) {
                if (preg_match('#/(?:\w*constants|enum_cases)/([^/]+)#', $leaf, $matches)) {
                    $changed += self::getShortNames([$matches[1] => true]);
                }
            }
            foreach (array_diff_key($words, [$path => true]) as $other_path => $other_words) {
                foreach (array_intersect_key($changed, $other_words) as $name) {
                    throw self::getFailure($other_path . ' uses ' . $name . ', which changes in ' . $path);
                }
            }
        }

        // the files whose code may use what the overlaid files declare, directly or through other files
        $reached = $before;
        while ($names) {
            $used = $names;
            $names = [];
            foreach (array_diff_key($words, $reached) as $path => $file_words) {
                if (array_intersect_key($file_words, $used)) {
                    $reached[$path] = true;
                    $names += isset($after[$path]) ? self::getNames($after[$path]) : [];
                }
            }
        }

        foreach (array_keys(array_intersect_key($after, $reached)) as $path) {
            $file_storage = $codebase->file_storage_provider->get($path);
            foreach ($codebase->getConstantsOfFile($file_storage) as $constant => $type) {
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
     * @return array<string, string> see getWords()
     * @psalm-pure
     */
    private static function getNames(array $declarations): array
    {
        return self::getShortNames(
            $declarations['functions'] + $declarations['classlikes'] + $declarations['constants'],
        );
    }

    /**
     * @param array<string, true> $declarations by name
     * @return array<string, string> the words of the names, without their namespaces
     * @psalm-pure
     */
    private static function getShortNames(array $declarations): array
    {
        return self::getWords(implode(' ', (array) preg_replace('/^.*\\\\/', '', array_keys($declarations))));
    }

    /**
     * @return array<string, string> by the lowercase word, as PHP ignores the case of most names
     * @psalm-pure
     */
    private static function getWords(string $code): array
    {
        preg_match_all('/[\w\x80-\xff]+/', $code, $matches);

        $words = $matches[0] ?? [];

        return array_combine(array_map(strtolower(...), $words), $words);
    }
}

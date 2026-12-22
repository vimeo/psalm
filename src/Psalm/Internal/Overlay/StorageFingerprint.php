<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Closure;
use InvalidArgumentException;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\AttributeArg;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\EnumCaseStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyHookStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Union;
use Throwable;
use WeakMap;

use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function hash;
use function is_a;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function ksort;
use function serialize;
use function strrpos;
use function strtolower;
use function substr;

use const SORT_STRING;

/**
 * What other files can observe of a file: the storages the scanner makes of it, without positions. Comparing
 * them before and after an overlay is rescanned tells what the overlay changes for other files.
 *
 * Properties are compared unless they are known to say nothing of the kind, so a property added later makes
 * storages differ: the failure direction is that more files are analysed than needed.
 *
 * @psalm-import-type GeneratedNames from IssueDiff
 * @internal
 */
final class StorageFingerprint
{
    private const POSITION = 'where something is in the file';
    private const CACHE = 'a cache of what other properties give, computed when it is first asked for';

    /** The properties that are not compared, by the class declaring them, and why */
    public const IGNORED_PROPERTIES = [
        Aliases::class => [
            'uses_start' => self::POSITION,
            'uses_end' => self::POSITION,
            'namespace_first_stmt_start' => self::POSITION,
        ],
        LinkableTypeAlias::class => [
            'line_number' => self::POSITION,
            'start_offset' => self::POSITION,
            'end_offset' => self::POSITION,
        ],
        FileStorage::class => [
            'scan_issues' => 'the issues of the file itself, which a cached storage and one scanned again do not hold'
                . ' alike',
        ],
        ClassLikeStorage::class => [
            'location' => self::POSITION,
            'stmt_location' => self::POSITION,
            'namespace_name_location' => self::POSITION,
            'template_default_locations' => self::POSITION,
        ],
        FunctionLikeStorage::class => [
            'location' => self::POSITION,
            'stmt_location' => self::POSITION,
            'return_type_location' => self::POSITION,
            'signature_return_type_location' => self::POSITION,
            'template_default_locations' => self::POSITION,
            'global_type_locations' => self::POSITION,
            'throw_locations' => self::POSITION,
            'unused_docblock_parameters' => self::POSITION,
        ],
        MethodStorage::class => [
            'self_out_type_location' => self::POSITION,
        ],
        PropertyStorage::class => [
            'location' => self::POSITION,
            'stmt_location' => self::POSITION,
            'type_location' => self::POSITION,
            'signature_type_location' => self::POSITION,
        ],
        PropertyHookStorage::class => [
            'location' => self::POSITION,
        ],
        FunctionLikeParameter::class => [
            'location' => self::POSITION,
            'type_location' => self::POSITION,
            'signature_type_location' => self::POSITION,
        ],
        ClassConstantStorage::class => [
            'location' => self::POSITION,
            'type_location' => self::POSITION,
            'stmt_location' => self::POSITION,
        ],
        EnumCaseStorage::class => [
            'stmt_location' => self::POSITION,
        ],
        AttributeStorage::class => [
            'location' => self::POSITION,
            'name_location' => self::POSITION,
        ],
        AttributeArg::class => [
            'location' => self::POSITION,
        ],
        Union::class => [
            'id' => self::CACHE,
            'exact_id' => self::CACHE,
            'literal_string_types' => 'those of $types that are literal strings',
            'typed_class_strings' => 'those of $types that are class strings of a type',
            'literal_int_types' => 'those of $types that are literal ints',
            'literal_float_types' => 'those of $types that are literal floats',
            'parent_nodes' => 'the data flow of the analysis, which the scan has none of',
        ],
        Atomic::class => [
            'offset_start' => self::POSITION,
            'offset_end' => self::POSITION,
        ],
    ];

    /** Arrays keyed by an offset in the file */
    private const OFFSET_KEYED_FIELDS = [
        'suppressed_issues' => true,
        'docblock_suppressed_issues' => true,
        'namespace_aliases' => true,
    ];

    private const MAX_DEPTH = 60;

    private static int $too_deep = 0;

    /** @var array<class-string, array<string, string>> */
    private static array $ignored_properties = [];

    /** @var WeakMap<Union, string> those of the types of the current signature */
    private static WeakMap $type_fingerprints;

    /**
     * @return array{file: mixed, classlikes: mixed}|null null if the file is not scanned
     */
    public static function getSignature(Codebase $codebase, string $file_path): ?array
    {
        try {
            $file_storage = $codebase->file_storage_provider->get($file_path);
        } catch (InvalidArgumentException) {
            return null;
        }

        $classlikes = [];
        foreach ($file_storage->classlikes_in_file as $fq_classlike_name) {
            try {
                $classlikes[strtolower($fq_classlike_name)]
                    = $codebase->classlike_storage_provider->get($fq_classlike_name);
            } catch (InvalidArgumentException) {
                $classlikes[strtolower($fq_classlike_name)] = null;
            }
        }
        ksort($classlikes);
        $generated = IssueDiff::getGeneratedNames([$file_path]);
        /** @var WeakMap<Union, string> */
        self::$type_fingerprints = new WeakMap();

        return [
            'file' => self::withoutPositions($codebase, $generated, $file_storage),
            'classlikes' => self::withoutPositions($codebase, $generated, $classlikes),
        ];
    }

    /**
     * The paths of the leaves two signatures differ in, with what differs: "changed", or the side a key is on
     *
     * @return list<array{string, 'changed'|'added'|'removed'}>
     */
    public static function getDifferences(mixed $before, mixed $after, string $at = ''): array
    {
        if (is_array($before) && is_array($after)) {
            $differences = [];
            foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
                $path = $at . '/' . $key;

                if (!array_key_exists($key, $before)) {
                    $differences[] = [$path, 'added'];
                } elseif (!array_key_exists($key, $after)) {
                    $differences[] = [$path, 'removed'];
                } else {
                    $differences = [...$differences, ...self::getDifferences($before[$key], $after[$key], $path)];
                }
            }

            return $differences;
        }

        return serialize($before) === serialize($after) ? [] : [[$at, 'changed']];
    }

    /**
     * @param GeneratedNames $generated
     * @return scalar|array<array-key, mixed>|null
     */
    private static function withoutPositions(
        Codebase $codebase,
        array $generated,
        mixed $value,
        int $depth = 0,
    ): string|int|float|bool|array|null {
        if ($value instanceof CodeLocation || $value instanceof Closure) {
            return null;
        }

        if ($value instanceof Union) {
            // the type of the items of a list is in it twice, and so is the one of theirs
            return self::$type_fingerprints[$value] ??= hash('xxh128', serialize(
                self::getProperties($codebase, $generated, $value, 0),
            ));
        }

        if ($value instanceof CodeIssue) {
            return [$value::class, self::normalizeString($value->message, $generated)];
        }

        if ($value instanceof UnresolvedConstantComponent) {
            // the scanner resolves a constant expression at once when it knows the classes it names, and leaves it
            // for later otherwise: the same value either way
            try {
                return self::withoutPositions(
                    $codebase,
                    $generated,
                    new Union([ConstantTypeResolver::resolve($codebase->classlikes, $value)]),
                    $depth,
                );
            } catch (Throwable) {
                return ['#' => $value::class, 'unresolved' => serialize($value)];
            }
        }

        if ($depth > self::MAX_DEPTH) {
            // what is not compared differs
            return '*too deep* ' . ++self::$too_deep;
        }

        if (is_object($value)) {
            return self::getProperties($codebase, $generated, $value, $depth);
        }

        if (is_array($value)) {
            $data = [];
            $positioned = 0;
            foreach (array_keys($value) as $key) {
                $normalized_key = is_string($key) ? self::normalizeString($key, $generated) : $key;
                // several closures or anonymous classes of a file, in file order
                $data[$normalized_key === $key ? $key : $normalized_key . '#' . $positioned++]
                    = self::withoutPositions($codebase, $generated, $value[$key], $depth + 1);
            }
            // the order says nothing, in the hash of a type either: `int|string` is `string|int`
            ksort($data, SORT_STRING);

            return $data;
        }

        if (is_string($value)) {
            return self::normalizeString($value, $generated);
        }

        // resources and closed resources are not part of a storage
        return is_scalar($value) ? $value : null;
    }

    /**
     * @param GeneratedNames $generated
     * @return array<string, scalar|array|null>
     */
    private static function getProperties(Codebase $codebase, array $generated, object $value, int $depth): array
    {
        $ignored_properties = self::$ignored_properties[$value::class]
            ??= self::getIgnoredProperties($value::class);
        $data = ['#' => $value::class];
        $properties = (array) $value;
        foreach (array_keys($properties) as $key) {
            $nul = strrpos((string) $key, "\0");
            $name = $nul === false ? (string) $key : substr((string) $key, $nul + 1);

            if (isset($ignored_properties[$name])) {
                continue;
            }

            $data[$name] = isset(self::OFFSET_KEYED_FIELDS[$name]) && is_array($properties[$key])
                ? self::withoutPositions($codebase, $generated, array_values($properties[$key]), $depth + 1)
                : self::withoutPositions($codebase, $generated, $properties[$key], $depth + 1);
        }

        return $data;
    }

    /**
     * @param class-string $class
     * @return array<string, string> property => why it is not compared
     * @psalm-pure
     */
    private static function getIgnoredProperties(string $class): array
    {
        $ignored = [];
        foreach (self::IGNORED_PROPERTIES as $declaring_class => $properties) {
            if (is_a($class, $declaring_class, true)) {
                $ignored += $properties;
            }
        }

        return $ignored;
    }

    /**
     * Names that contain the position of what they name: closures and anonymous classes of the file
     *
     * @param GeneratedNames $generated
     * @psalm-pure
     */
    private static function normalizeString(string $value, array $generated): string
    {
        return IssueDiff::normalizeGeneratedNames($value, $generated);
    }
}

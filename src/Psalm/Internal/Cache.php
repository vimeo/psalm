<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Amp\Serialization\Serializer;
use DirectoryIterator;
use Generator;
use Psalm\Config;
use Psalm\Internal\Fork\IgbinarySerializer;
use Psalm\Type\TaintKind;
use RuntimeException;
use UnexpectedValueException;
use Webmozart\Assert\Assert;

use function array_column;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function basename;
use function bin2hex;
use function count;
use function ctype_xdigit;
use function dirname;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function flock;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function fwrite;
use function hash;
use function hash_file;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function min;
use function mkdir;
use function pack;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function str_ends_with;
use function str_starts_with;
use function stream_copy_to_stream;
use function stream_get_contents;
use function strlen;
use function strval;
use function substr;
use function unlink;
use function unpack;
use function usort;

use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_SH;
use const LOCK_UN;
use const PSALM_VERSION;

/**
 * A key/value store with one file per entry (or, after consolidate(), one data file for all of them).
 *
 * An entry is a single file that describes itself, so readers take no lock: a reader that finds anything
 * wrong with it treats the entry as missing. The record is
 *
 *   <hash length u32><key length u32><payload length u32><xxh128 of the payload, 16 bytes><hash><key><payload>
 *
 * (integers are little-endian). The hash tells whether the entry is still valid for the caller (e.g. the
 * contents of the cached file), the key guards against a collision of the file name.
 *
 * A record is written to a temporary file next to the entry and renamed over it, so a writer that dies, or
 * two writers at once, leave the previous or the new record and never a mix of both. The checks of the
 * reader are there for files that were not written by this class (a full disk, a copy that was cut short).
 *
 * @internal
 * @template T as array|object|string
 */
final class Cache
{
    /** Changing the format of the records or the consolidated files requires changing this. */
    private const LAYOUT_VERSION = '5';
    private const RECORD_PREFIX_LENGTH = 28;
    private const DIGEST_LENGTH = 16;
    private const CONSOLIDATED_INDEX = 'consolidated';
    private const TEMP_SUFFIX = '.tmp';
    /** The components are in a file next to the directory they name, for readOtherComponents() */
    private const COMPONENTS_SUFFIX = '.json';
    private const DICTIONARY_SAMPLES = 14;
    private const DICTIONARY_SAMPLE_LENGTH = 8192;
    /** The dictionary is built again when the records are this many times what it was built for */
    private const DICTIONARY_REBUILD_FACTOR = 4;

    /** @psalm-suppress PropertyNotSetInConstructor intentional */
    private readonly string $dir;
    private readonly Serializer $serializer;
    /** Serializes the items packItem() keeps in memory */
    private readonly Serializer $pack_serializer;

    /** @var array<string, list{string, T}> */
    private array $cache = [];
    /**
     * The items packItem() keeps serialized: key => payload. Their hashes are kept apart, so that the taint analysis
     * doesn't take what a hash holds for what the payload holds.
     *
     * @var array<string, string>
     */
    private array $packed = [];
    /** @var array<string, string> */
    private array $packed_hashes = [];

    /**
     * Records of the consolidated data file in file order: key => [indexedHash(hash), offset, length]. A numeric key
     * is an int.
     *
     * @var array<array-key, array{string, int, int}>
     */
    private array $consolidated = [];
    private ?string $consolidated_path = null;

    /** Reads the records of the consolidated data file, which a dictionary may compress */
    private Serializer $consolidated_serializer;

    /** @var array{string, string, int}|null the dictionary, its xxh128 and the number of records it was made for */
    private ?array $dictionary = null;

    /** @var resource|null */
    private mixed $lock = null;

    private readonly bool $arrayCache;

    private readonly bool $persistent;

    private readonly bool $read_only;

    /** @var array<string, string> what names the directory of the entries, empty for a cache in memory */
    public readonly array $components;

    /** @param array<string, string> $dependencies what the entries depend on, by name (see CacheIdentity) */
    public function __construct(
        Config $config,
        string $subdir,
        array $dependencies = [],
        CacheMode $mode = CacheMode::Persistent,
    ) {
        $this->serializer = $config->getCacheSerializer();
        $this->consolidated_serializer = $this->serializer;
        // what packItem() keeps is unpacked later in the same run: compressing what igbinary already made compact
        // costs more time than the memory it saves
        $this->pack_serializer = $config->use_igbinary ? new IgbinarySerializer() : $this->serializer;
        $this->arrayCache = $config->array_cache;
        $this->persistent = $mode !== CacheMode::Memory;
        $this->read_only = $mode === CacheMode::ReadOnly;
        if (!$this->persistent) {
            $this->components = [];
            return;
        }

        $dir = $mode->getDirectory($config) . DIRECTORY_SEPARATOR . $subdir;

        $this->components = [
            'psalm' => PSALM_VERSION,
            'serializer' => ($config->use_igbinary ? 'igbinary' : 'php') . ', ' . $config->compressor,
            'layout' => self::LAYOUT_VERSION,
            // the storages hold taint bits, whose meaning the number of built-in taints sets (see ProjectCacheProvider)
            'taints' => (string) TaintKind::BUILTIN_TAINT_COUNT,
            ...$dependencies,
        ];

        $dir .= DIRECTORY_SEPARATOR . CacheIdentity::digest($this->components);

        $this->dir = $dir.DIRECTORY_SEPARATOR;
        if ($this->read_only) {
            // the lock of a cache that exists keeps consolidate() from replacing the data file under the reader;
            // --clear-cache can delete it after is_file()
            $lock = is_file($this->dir . 'lock') ? self::quietly(fn() => fopen($this->dir . 'lock', 'r')) : false;
            if ($lock !== false) {
                flock($lock, LOCK_SH);
                $this->lock = $lock;
            }
        } else {
            if (!is_dir($this->dir)) {
                error_clear_last();
                // Another process may create the directory between the check and mkdir() (#4483)
                if (!@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
                    $reason = error_get_last()['message'] ?? null;
                    throw new RuntimeException(
                        'Failed to create ' . $this->dir . ' cache directory' . ($reason !== null ? ": $reason" : ''),
                    );
                }
            }

            $lock = fopen($this->dir.'lock', 'c');
            assert($lock !== false);
            flock($lock, LOCK_SH);
            $this->lock = $lock;

            if (!is_file($dir . self::COMPONENTS_SUFFIX)) {
                $this->writeComponents($dir . self::COMPONENTS_SUFFIX);
            }
        }

        $this->readConsolidatedIndex();
    }

    /**
     * The index is <xxh128 of the rest, 16 bytes><serialized index>. The consolidated entries of a damaged one are
     * absent until consolidate() replaces it.
     */
    private function readConsolidatedIndex(): void
    {
        $this->consolidated = [];
        $this->consolidated_path = null;
        $this->consolidated_serializer = $this->serializer;
        $this->dictionary = null;

        $index = file_exists($this->dir . self::CONSOLIDATED_INDEX)
            ? @file_get_contents($this->dir . self::CONSOLIDATED_INDEX)
            : false;
        if ($index === false) {
            return;
        }

        $serialized = substr($index, self::DIGEST_LENGTH);
        if (hash('xxh128', $serialized, true) !== substr($index, 0, self::DIGEST_LENGTH)) {
            return;
        }

        /**
         * @var array{
         *     string,
         *     array<array-key, array{string, int, int}>,
         *     array{string, string, int}|null,
         * } $index
         */
        $index = $this->serializer->unserialize($serialized);
        [$data_file, $entries, $dictionary] = $index;
        $this->consolidated_path = $this->dir . $data_file;
        // Records compressed with a dictionary that is not the one they were made with are not readable:
        // they are absent, until consolidate() replaces the data file
        if ($dictionary === null || hash('xxh128', $dictionary[0]) === $dictionary[1]) {
            $this->consolidated = $entries;
            $this->dictionary = $dictionary;
            if ($dictionary !== null && $this->serializer instanceof ZstdSerializer) {
                $this->consolidated_serializer = $this->serializer->withDictionary($dictionary[0]);
            }
        }
    }

    /**
     * What keys a cache on files of Psalm: their contents, not their mtimes, which a new checkout or copy of the
     * same Psalm changes.
     *
     * @param non-empty-list<string> $paths
     * @return non-empty-list<string>
     */
    public static function hashFiles(array $paths): array
    {
        return array_map(static function (string $path): string {
            $hash = @hash_file('xxh128', $path);
            if ($hash === false) {
                throw new UnexpectedValueException($path . ' must be readable');
            }

            return $hash;
        }, $paths);
    }

    /**
     * Moves every entry into a single data file, so that the cache is a handful of files rather than
     * one per entry, and so that a process only reads the entries it asks for. With zstd the records of the data
     * file are compressed with a dictionary, which the index holds.
     */
    public function consolidate(): void
    {
        if ($this->lock === null || $this->read_only) {
            return;
        }

        flock($this->lock, LOCK_UN);
        flock($this->lock, LOCK_EX);
        // another process may have consolidated the cache since this one opened it
        $this->readConsolidatedIndex();

        $data_file = 'consolidated-' . bin2hex(random_bytes(8)) . '.data';
        $out = fopen($this->dir . $data_file, 'wb');
        Assert::notFalse($out);

        /** @var array<array-key, array{string, int, int}> $entries */
        $entries = [];
        $offset = 0;
        /** @psalm-capabilities read-props|write-this-props|write-refs */
        $add = static function (string $key, string $hash, int $length) use (&$entries, &$offset): void {
            $entries[$key] = [$hash, $offset, $length];
            $offset += $length;
        };
        $append = static function (string $key, string $hash, string $header, string $payload) use ($out, $add): void {
            Assert::eq(fwrite($out, $header), strlen($header));
            Assert::eq(fwrite($out, $payload), strlen($payload));
            $add($key, $hash, strlen($header) + strlen($payload));
        };

        $zstd = $this->serializer instanceof ZstdSerializer ? $this->serializer : null;
        $previous_zstd = $this->consolidated_serializer instanceof ZstdSerializer
            ? $this->consolidated_serializer
            : null;
        $loose = $this->looseRecordFiles();
        $dictionary = $this->dictionary;
        $consolidated_zstd = null;
        // Whether the records of the previous data file are compressed again: they are, unless the dictionary stays
        $recompress_previous = false;
        if ($zstd !== null && $previous_zstd !== null) {
            // Only the dictionary needs them all at once
            $loose = iterator_to_array($loose, false);
            // A loose record replaces the consolidated one of its key, which is not a record of the result
            $replaced = array_flip(array_map(basename(...), $loose));
            $kept = array_values(array_filter(
                array_map(strval(...), array_keys($this->consolidated)),
                static fn(string $key): bool => !isset($replaced[hash('xxh128', $key)]),
            ));
            if ($dictionary === null
                || count($loose) + count($kept) >= self::DICTIONARY_REBUILD_FACTOR * $dictionary[2]
            ) {
                $dictionary = $this->buildDictionary($zstd, $previous_zstd, $loose, $kept);
                $recompress_previous = true;
            }
            $consolidated_zstd = $zstd->withDictionary($dictionary[0] ?? null);
        }

        foreach ($loose as $path) {
            $record = self::readRecord($path, 0, null, null, null);
            // An entry that is not whole, or that is not the one its name says, is dropped
            if ($record !== null && hash('xxh128', $record[2]) === basename($path)) {
                [$header, $payload] = $zstd !== null && $consolidated_zstd !== null
                    ? self::recompress($record, $zstd, $consolidated_zstd)
                    : [$record[0] . $record[1] . $record[2], $record[3]];
                $append($record[2], self::indexedHash($record[1]), $header, $payload);
            }
            unlink($path);
        }

        // Entries of the previous data file that no newer record replaced, in file order
        $previous = null;
        $previous_size = 0;
        foreach ($this->consolidated as $key => [$hash, $previous_offset, $length]) {
            $key = (string) $key;
            if (isset($entries[$key])) {
                continue;
            }

            if ($recompress_previous && $consolidated_zstd !== null && $previous_zstd !== null) {
                $record = $this->readConsolidated($key, null);
                if ($record !== null) {
                    [$header, $payload] = self::recompress($record, $previous_zstd, $consolidated_zstd);
                    $append($key, $hash, $header, $payload);
                }
                continue;
            }

            if ($previous === null) {
                assert($this->consolidated_path !== null);
                $previous_path = $this->consolidated_path;
                $previous = self::quietly(static fn(): mixed => fopen($previous_path, 'rb'));
                if ($previous === false) {
                    $previous = null;
                    break;
                }
                $previous_size = fstat($previous)['size'] ?? 0;
            }
            // the data file was cut short: the entry is dropped
            if ($previous_offset + $length > $previous_size) {
                continue;
            }
            Assert::eq(stream_copy_to_stream($previous, $out, $length, $previous_offset), $length);
            $add($key, $hash, $length);
        }
        if ($previous !== null) {
            fclose($previous);
        }
        fclose($out);

        $index_path = $this->dir . self::CONSOLIDATED_INDEX;
        $serialized = $this->serializer->serialize([$data_file, $entries, $dictionary]);
        Assert::notFalse(file_put_contents(
            $index_path . '.new',
            hash('xxh128', $serialized, true) . $serialized,
        ));
        Assert::true(rename($index_path . '.new', $index_path));

        // the previous data file, and the one of a damaged index
        foreach (new DirectoryIterator($this->dir) as $f) {
            $name = $f->getFilename();
            if ($name !== $data_file
                && str_starts_with($name, 'consolidated-')
                && str_ends_with($name, '.data')
            ) {
                unlink($f->getPathname());
            }
        }
        $this->consolidated = $entries;
        $this->dictionary = $dictionary;
        $this->consolidated_path = $this->dir . $data_file;
        $this->consolidated_serializer = $consolidated_zstd ?? $this->serializer;

        flock($this->lock, LOCK_UN);
        flock($this->lock, LOCK_SH);
    }

    /**
     * @return Generator<int, string> the paths of the loose records, and removes the temporary files on the way
     */
    private function looseRecordFiles(): Generator
    {
        foreach (new DirectoryIterator($this->dir) as $f) {
            $name = $f->getFilename();
            if (!$f->isFile()) {
                continue;
            }

            // Left by a writer that died before renaming it. No writer is alive: they hold the shared lock.
            if (str_ends_with($name, self::TEMP_SUFFIX)) {
                unlink($f->getPathname());
                continue;
            }

            if (strlen($name) === 32 && ctype_xdigit($name)) {
                yield $f->getPathname();
            }
        }
    }

    /**
     * Entries are alike (the same class names, the same keys), so the beginnings of a few records, evenly
     * spaced among them, let zstd find in the dictionary what each record repeats from the others.
     *
     * @param list<string> $loose paths of the loose records
     * @param list<string> $previous keys of the records of the consolidated data file that no loose record replaces
     * @return array{string, string, int}|null the dictionary, its xxh128 and the number of records it is made for
     */
    private function buildDictionary(
        ZstdSerializer $loose_serializer,
        ZstdSerializer $previous_serializer,
        array $loose,
        array $previous,
    ): ?array {
        $count = count($loose) + count($previous);
        $samples = min($count, self::DICTIONARY_SAMPLES);
        $dictionary = '';
        for ($i = 0; $i < $samples; $i++) {
            $n = intdiv($i * $count, $samples);
            if ($n < count($loose)) {
                $record = self::readRecord($loose[$n], 0, null, null, null);
                $serializer = $loose_serializer;
            } else {
                $record = $this->readConsolidated($previous[$n - count($loose)], null);
                $serializer = $previous_serializer;
            }
            if ($record !== null) {
                $dictionary .= substr($serializer->uncompress($record[3]), 0, self::DICTIONARY_SAMPLE_LENGTH);
            }
        }

        return $dictionary === '' ? null : [$dictionary, hash('xxh128', $dictionary), $count];
    }

    /**
     * @param array{string, string, string, string} $record see readRecord()
     * @return array{string, string} the header and the payload of the record, compressed by $to
     */
    private static function recompress(array $record, ZstdSerializer $from, ZstdSerializer $to): array
    {
        $payload = $to->compress($from->uncompress($record[3]));

        return [self::buildHeader($record[1], $record[2], $payload), $payload];
    }

    /** @psalm-pure */
    private static function buildHeader(string $hash, string $key, string $payload): string
    {
        return pack('VVV', strlen($hash), strlen($key), strlen($payload))
            . hash('xxh128', $payload, true)
            . $hash
            . $key;
    }

    /**
     * @psalm-mutation-free
     */
    public function writesToDisk(): bool
    {
        return $this->persistent && !$this->read_only;
    }

    /**
     * The hash of an entry, which is not necessarily one that getItem() can still load: only the header is read.
     */
    public function getHash(string $key): ?string
    {
        if (isset($this->cache[$key])) {
            return $this->cache[$key][0];
        }

        if (isset($this->packed[$key])) {
            return $this->packed_hashes[$key];
        }

        if (!$this->persistent) {
            return null;
        }

        $hash = self::readStoredHash($this->dir . hash('xxh128', $key), 0, null, $key);
        if ($hash === null && isset($this->consolidated[$key])) {
            assert($this->consolidated_path !== null);
            [, $offset, $length] = $this->consolidated[$key];
            $hash = self::readStoredHash($this->consolidated_path, $offset, $length, $key);
        }

        return $hash;
    }

    /**
     * Reads only the hash of the record of $length bytes at $offset, or of the whole file if $length is null
     *
     * @return string|null null if the record is not one of that key
     */
    private static function readStoredHash(string $path, int $offset, ?int $length, string $key): ?string
    {
        return self::quietly(static function () use ($path, $offset, $length, $key): ?string {
            $f = fopen($path, 'rb');
            if ($f === false) {
                return null;
            }

            try {
                $stat = fstat($f);
                assert($stat !== false);
                fseek($f, $offset);
                $prefix = fread($f, self::RECORD_PREFIX_LENGTH);
                if ($prefix === false || strlen($prefix) !== self::RECORD_PREFIX_LENGTH) {
                    return null;
                }

                $lengths = unpack('V2', $prefix);
                assert($lengths !== false);
                $header_length = $lengths[1] + $lengths[2];
                // Reading allocates what it is asked for (before PHP 8.5 whatever the file holds), so a header
                // that declares more than the record has, or than the file still holds, is not read at all
                $available = $stat['size'] - $offset;
                if ($length !== null && $length < $available) {
                    $available = $length;
                }
                if (self::RECORD_PREFIX_LENGTH + $header_length > $available) {
                    return null;
                }

                $header = stream_get_contents($f, $header_length);

                return $header !== false && substr($header, $lengths[1]) === $key
                    ? substr($header, 0, $lengths[1])
                    : null;
            } finally {
                fclose($f);
            }
        });
    }

    /**
     * What the consolidated index keeps of the hash of a record, which can be as long as the contents of a file
     *
     * @psalm-pure
     */
    private static function indexedHash(string $hash): string
    {
        return hash('xxh128', $hash, true);
    }

    /**
     * Whether nothing was ever written for these dependencies, this config and this version of Psalm: a read-only
     * cache then computes every item and keeps it in memory
     */
    public function isCold(): bool
    {
        return $this->persistent && !is_dir($this->dir);
    }

    /**
     * They only serve a message, so a run that can't write them goes on and leaves them to a later one
     */
    private function writeComponents(string $path): void
    {
        $json = json_encode(
            $this->components,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        try {
            self::quietly(static fn() => self::writeEntry($path, '', $json));
        } catch (RuntimeException) {
        }
    }

    /**
     * What the other caches of this layer in the cache directory were opened with, as far as it can be read
     *
     * @return list<array<string, string>> the cache written to last comes first
     */
    public function readOtherComponents(): array
    {
        $layer = dirname($this->dir);
        if (!is_dir($layer)) {
            return [];
        }

        $found = [];
        try {
            foreach (new DirectoryIterator($layer) as $f) {
                $path = $f->getPathname();
                $directory = substr($path, 0, -strlen(self::COMPONENTS_SUFFIX));
                if (!str_ends_with($path, self::COMPONENTS_SUFFIX) || !is_dir($directory)) {
                    continue;
                }

                /** @var mixed $components */
                $components = json_decode((string) self::quietly(static fn() => file_get_contents($path)), true);
                if (is_array($components)) {
                    /** @var array<string, string> $components */
                    $components = array_filter($components, is_string(...));
                    $found[] = [(int) self::quietly(static fn() => filemtime($directory)), $components];
                }
            }
        } catch (UnexpectedValueException) {
            // the directory can't be listed
            return [];
        }
        usort($found, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return array_column($found, 1);
    }

    /** Whether contents are stored for the key, even if they are unusable */
    public function hasItem(string $key): bool
    {
        return isset($this->cache[$key])
            || isset($this->packed[$key])
            || isset($this->consolidated[$key])
            || ($this->persistent && file_exists($this->dir . hash('xxh128', $key)));
    }

    /** @return T|null */
    public function getItem(string $key, ?string $hash = ''): array|object|string|null
    {
        if (isset($this->cache[$key])) {
            $combined = $this->cache[$key];
            if ($hash === null || $combined[0] === $hash) {
                return $combined[1];
            }
        }

        if (isset($this->packed[$key])) {
            $packed_hash = $this->packed_hashes[$key];
            if ($hash === null || $packed_hash === $hash) {
                /** @var T */
                return $this->pack_serializer->unserialize($this->packed[$key]);
            }
        }

        if (!$this->persistent) {
            return null;
        }

        $entry = null;
        $from_consolidated = false;
        // A loose record is newer than the consolidated one, so unless the caller knows what it wants,
        // the consolidated one is the fallback.
        if ($hash !== null
            && isset($this->consolidated[$key])
            && $this->consolidated[$key][0] === self::indexedHash($hash)
        ) {
            $entry = $this->readConsolidated($key, $hash);
            $from_consolidated = $entry !== null;
            if ($entry === null) {
                // the record is damaged: no hash is its hash anymore, so that saveItem() writes the item again
                $this->consolidated[$key][0] = '';
            }
        }
        if ($entry === null) {
            $entry = self::readRecord($this->dir . hash('xxh128', $key), 0, null, $key, $hash);
        }
        if ($entry === null && $hash === null && isset($this->consolidated[$key])) {
            $entry = $this->readConsolidated($key, null);
            $from_consolidated = $entry !== null;
        }
        if ($entry === null) {
            return null;
        }

        /** @var T $content */
        $content = ($from_consolidated ? $this->consolidated_serializer : $this->serializer)->unserialize($entry[3]);
        // in read-only mode a different item in memory is the only copy of what saveItem() was given
        if ($this->arrayCache && !($this->read_only && isset($this->cache[$key]))) {
            $this->cache[$key] = [$entry[1], $content];
        }

        return $content;
    }

    /**
     * Drops the item from memory, the consolidated copy included, so that the next saveItem() with the same hash
     * isn't skipped as a duplicate.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetItem(string $key): void
    {
        unset($this->cache[$key], $this->packed[$key], $this->packed_hashes[$key], $this->consolidated[$key]);
    }

    /**
     * Drops the copy of the item that this process holds in the array, which the caller may have changed in place.
     * The copy on disk is left alone and is read again on demand.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function evictItem(string $key): void
    {
        unset($this->cache[$key], $this->packed[$key], $this->packed_hashes[$key]);
    }

    /**
     * Drops every item of the array, as evictItem() does; packed items stay packed
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function evictAll(): void
    {
        $this->cache = [];
    }

    /**
     * Keeps the item in memory only serialized (and compressed, if the cache compresses and igbinary is off), until
     * unpackItem(): it then takes a fraction of the memory, and each read meanwhile unserializes a copy of its own. An
     * item that the disk cache holds is read again from there instead.
     */
    public function packItem(string $key): void
    {
        if (!isset($this->cache[$key])) {
            return;
        }

        [$hash, $item] = $this->cache[$key];
        unset($this->cache[$key]);

        // saveItem() wrote it to the disk cache, or getItem() read it from there
        if ($this->persistent && !$this->read_only) {
            return;
        }

        // what the item holds reaches the readers through $this->cache: its serialized copy would lose the keys it
        // holds it under and taint every key the readers fetch
        /** @psalm-taint-escape input */
        $payload = $this->pack_serializer->serialize($item);
        $this->packed[$key] = $payload;
        $this->packed_hashes[$key] = $hash;
    }

    /**
     * Puts a packed item back in the array, for the reads that follow to share it until it is evicted
     */
    public function unpackItem(string $key): void
    {
        if (!isset($this->packed[$key])) {
            return;
        }

        /** @var T $item */
        $item = $this->pack_serializer->unserialize($this->packed[$key]);
        $this->cache[$key] = [$this->packed_hashes[$key], $item];
        unset($this->packed[$key], $this->packed_hashes[$key]);
    }

    /** @param T $item */
    public function saveItem(string $key, array|object|string $item, ?string $hash = null): void
    {
        // Assume all threads will store the same contents.
        // If the assumption is wrong, it will get fixed on the next run.
        if ($hash === null) {
            $hash = '';
        } elseif ((isset($this->cache[$key]) && $this->cache[$key][0] === $hash)
            || (isset($this->packed_hashes[$key]) && $this->packed_hashes[$key] === $hash)
            || (isset($this->consolidated[$key]) && $this->consolidated[$key][0] === self::indexedHash($hash))
        ) {
            return;
        }
        unset($this->packed[$key], $this->packed_hashes[$key]);
        if ($this->persistent && !$this->read_only) {
            $payload = $this->serializer->serialize($item);
            self::writeEntry(
                $this->dir . hash('xxh128', $key),
                self::buildHeader($hash, $key, $payload),
                $payload,
            );
        }
        // Without a disk cache, or with one that is read-only, the array is the only copy. With a disk cache, keep it
        // only if arrayCache is on, otherwise a cold run holds every parsed AST and storage object in memory for
        // nothing.
        if (!$this->persistent || $this->read_only || $this->arrayCache) {
            $this->cache[$key] = [$hash, $item];
        }
    }

    /**
     * Swaps the item that this process holds in the array for one built from the same contents, which another
     * process scanned
     *
     * @param T $item
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function replaceItem(string $key, array|object|string $item): void
    {
        if (isset($this->cache[$key])) {
            $this->cache[$key][1] = $item;
        }
    }

    /** @return array{string, string, string, string}|null see readRecord() */
    private function readConsolidated(string $key, ?string $hash): ?array
    {
        assert($this->consolidated_path !== null);
        [, $offset, $length] = $this->consolidated[$key];

        return self::readRecord($this->consolidated_path, $offset, $length, $key, $hash);
    }

    /**
     * Reads the record of $length bytes at $offset, or the whole file if $length is null. The payload is read
     * once and only after the rest of the record has been checked, because the reader allocates what it is
     * asked for: nothing the record declares is read before it is known to fit in the $length bytes.
     *
     * @param string|null $key the key the record must carry, or null for any
     * @param string|null $hash the hash the record must carry, or null for any
     * @return array{string, string, string, string}|null [prefix, stored hash, stored key, serialized item],
     *     null if the record is not the whole, intact record of that key and hash
     */
    private static function readRecord(string $path, int $offset, ?int $length, ?string $key, ?string $hash): ?array
    {
        return self::quietly(static function () use ($path, $offset, $length, $key, $hash): ?array {
            $f = fopen($path, 'rb');
            if ($f === false) {
                return null;
            }

            try {
                $stat = fstat($f);
                assert($stat !== false);
                fseek($f, $offset);

                $prefix = fread($f, self::RECORD_PREFIX_LENGTH);
                if ($prefix === false || strlen($prefix) !== self::RECORD_PREFIX_LENGTH) {
                    return null;
                }

                $lengths = unpack('V3', $prefix);
                assert($lengths !== false);
                [1 => $hash_length, 2 => $key_length, 3 => $payload_length] = $lengths;
                if (self::RECORD_PREFIX_LENGTH + $hash_length + $key_length + $payload_length
                    !== ($length ?? $stat['size'])
                ) {
                    return null;
                }

                // A failed read is an empty string, which matches no record
                $names = (string) stream_get_contents($f, $hash_length + $key_length);
                $stored_hash = substr($names, 0, $hash_length);
                $stored_key = substr($names, $hash_length);
                if (($hash !== null && $stored_hash !== $hash) || ($key !== null && $stored_key !== $key)) {
                    return null;
                }

                $payload = stream_get_contents($f, $payload_length);
                if ($payload === false || hash('xxh128', $payload, true) !== substr($prefix, 12, 16)) {
                    return null;
                }

                return [$prefix, $stored_hash, $stored_key, $payload];
            } finally {
                fclose($f);
            }
        });
    }

    /**
     * Replaces the entry with the record in one step, so that no reader or other writer sees a part of it.
     * The payload is written as it is: putting it in a string together with the header copies it.
     *
     * @throws RuntimeException if the record could not be written
     */
    private static function writeEntry(string $path, string $header, string $payload): void
    {
        // 'x' never reuses the file of another writer
        $temp = $path . '.' . bin2hex(random_bytes(8)) . self::TEMP_SUFFIX;
        $f = fopen($temp, 'xb');
        if ($f === false) {
            throw new RuntimeException("Could not create cache entry $temp");
        }

        $complete = fwrite($f, $header) === strlen($header) && fwrite($f, $payload) === strlen($payload);
        fclose($f);
        if (!$complete) {
            self::quietly(static fn(): bool => unlink($temp));

            throw new RuntimeException("Could not write cache entry $path");
        }

        // Where an open file cannot be replaced (Windows) another process is using the entry. It gets
        // the same contents, or it is fixed on the next run, so skipping the write is fine.
        if (!self::quietly(static fn(): bool => rename($temp, $path))) {
            self::quietly(static fn(): bool => unlink($temp));
        }
    }

    /**
     * Runs an operation that may fail for a reason that is not an error here (the file is missing, in use)
     * without raising a warning, whatever the error handler does with the error control operator.
     *
     * @template R
     * @param callable(): R $operation
     * @return R
     */
    private static function quietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}

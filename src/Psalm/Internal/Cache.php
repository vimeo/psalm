<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Amp\Serialization\Serializer;
use DirectoryIterator;
use Generator;
use Psalm\Config;
use RuntimeException;
use Webmozart\Assert\Assert;

use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function basename;
use function bin2hex;
use function count;
use function ctype_digit;
use function ctype_xdigit;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function fwrite;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function intdiv;
use function is_dir;
use function is_file;
use function iterator_to_array;
use function min;
use function mkdir;
use function pack;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function str_ends_with;
use function stream_copy_to_stream;
use function stream_get_contents;
use function strlen;
use function strval;
use function substr;
use function unlink;
use function unpack;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_SH;
use const LOCK_UN;
use const PHP_VERSION_ID;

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
    /** Changing the format of the records, of the consolidated files or of the directories requires changing this. */
    private const LAYOUT_VERSION = '4';
    private const RECORD_PREFIX_LENGTH = 28;
    private const CONSOLIDATED_INDEX = 'consolidated';
    private const TEMP_SUFFIX = '.tmp';
    private const DICTIONARY_SAMPLES = 14;
    private const DICTIONARY_SAMPLE_LENGTH = 8192;
    /** The dictionary is built again when the records are this many times what it was built for */
    private const DICTIONARY_REBUILD_FACTOR = 4;

    /** <subdir>/<identity>/, which has a directory for each analysed PHP version; null in memory */
    private readonly ?string $versions_dir;

    /** The directory of the analysed PHP version's entries; null until open() makes it */
    private ?string $dir = null;

    private int $analysis_php_version_id = PHP_VERSION_ID;

    private readonly Serializer $serializer;

    /** @var array<string, list{string, T}> */
    private array $cache = [];

    /**
     * The in-memory entries of the analysed PHP versions that are not in use
     *
     * @var array<int, array<string, list{string, T}>>
     */
    private array $cache_by_version = [];

    /**
     * Records of the consolidated data file in file order: key => [hash, offset, length]. A numeric key is an int.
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

    public function __construct(
        Config $config,
        string $subdir,
        array $dependencies = [],
        CacheMode $mode = CacheMode::Persistent,
    ) {
        $this->serializer = $config->getCacheSerializer();
        $this->consolidated_serializer = $this->serializer;
        $this->arrayCache = $config->array_cache;
        $this->persistent = $mode !== CacheMode::Memory;
        $this->read_only = $mode === CacheMode::ReadOnly;
        if (!$this->persistent) {
            $this->versions_dir = null;
            return;
        }

        $hash = hash_init('xxh128');
        foreach ($dependencies as $dep) {
            hash_update($hash, (string) $dep);
            hash_update($hash, "\0");
        }
        hash_update($hash, $config->computeHash());
        hash_update($hash, "\0");
        hash_update($hash, $this->serializer->serialize($this->serializer));
        hash_update($hash, "\0");
        hash_update($hash, self::LAYOUT_VERSION);

        $this->versions_dir = $mode->getDirectory($config) . DIRECTORY_SEPARATOR . $subdir . DIRECTORY_SEPARATOR
            . hash_final($hash) . DIRECTORY_SEPARATOR;

        // the cache directory is there from now on, for what else the run keeps in it
        if (!$this->read_only) {
            self::makeDirectory($this->versions_dir);
        }
    }

    private static function makeDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        error_clear_last();
        // Another process may create the directory between the check and mkdir() (#4483)
        if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
            $reason = error_get_last()['message'] ?? null;
            throw new RuntimeException(
                'Failed to create ' . $dir . ' cache directory' . ($reason !== null ? ": $reason" : ''),
            );
        }
    }

    /**
     * Makes the cache read and write the entries of another analysed PHP version. The statements, storages and
     * references of a file depend on the version, so each version has its own directory.
     */
    public function setAnalysisPhpVersion(int $analysis_php_version_id): void
    {
        if ($analysis_php_version_id === $this->analysis_php_version_id) {
            return;
        }

        $this->cache_by_version[$this->analysis_php_version_id] = $this->cache;
        $this->cache = $this->cache_by_version[$analysis_php_version_id] ?? [];
        unset($this->cache_by_version[$analysis_php_version_id]);
        $this->analysis_php_version_id = $analysis_php_version_id;

        if ($this->lock !== null) {
            $lock = $this->lock;
            $this->lock = null;
            fclose($lock);
        }
        $this->dir = null;
        $this->consolidated = [];
        $this->consolidated_path = null;
        $this->consolidated_serializer = $this->serializer;
        $this->dictionary = null;
    }

    /**
     * Opens the directory of the analysed PHP version on first use, and returns it. A writable cache creates the
     * directory. The caches are opened late because they exist before the analysis knows its PHP version.
     */
    private function open(): string
    {
        if ($this->dir !== null) {
            return $this->dir;
        }

        assert($this->versions_dir !== null);
        $dir = $this->versions_dir . $this->analysis_php_version_id . DIRECTORY_SEPARATOR;
        if ($this->read_only) {
            // the lock of a cache that exists keeps consolidate() from replacing the data file under the reader;
            // --clear-cache can delete it after is_file()
            $lock = is_file($dir . 'lock') ? self::quietly(static fn() => fopen($dir . 'lock', 'r')) : false;
            if ($lock !== false) {
                flock($lock, LOCK_SH);
                $this->lock = $lock;
            }
        } else {
            self::makeDirectory($dir);

            $lock = fopen($dir . 'lock', 'c');
            assert($lock !== false);
            flock($lock, LOCK_SH);
            $this->lock = $lock;
        }
        $this->dir = $dir;

        $index = file_exists($dir . self::CONSOLIDATED_INDEX)
            ? @file_get_contents($dir . self::CONSOLIDATED_INDEX)
            : false;
        if ($index !== false) {
            /**
             * @var array{
             *     string,
             *     array<array-key, array{string, int, int}>,
             *     array{string, string, int}|null,
             * } $index
             */
            $index = $this->serializer->unserialize($index);
            [$data_file, $entries, $dictionary] = $index;
            $this->consolidated_path = $dir . $data_file;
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

        return $dir;
    }

    /**
     * Moves every entry into a single data file, so that the cache is a handful of files rather than
     * one per entry, and so that a process only reads the entries it asks for. With zstd the records of the data
     * file are compressed with a dictionary, which the index holds. It consolidates every analysed PHP version of
     * the cache, whichever version this process analyses for. A version that got no entry since its last
     * consolidation is left as it is.
     */
    public function consolidate(): void
    {
        if (!$this->persistent || $this->read_only) {
            return;
        }

        assert($this->versions_dir !== null);
        if (!is_dir($this->versions_dir)) {
            return;
        }

        // not glob(), which would read wildcards in the path of the cache directory
        $version_ids = [];
        foreach (new DirectoryIterator($this->versions_dir) as $f) {
            $name = $f->getFilename();
            if ($f->isDir() && ctype_digit($name) && self::hasNewFiles($f->getPathname())) {
                $version_ids[] = (int) $name;
            }
        }

        $analysis_php_version_id = $this->analysis_php_version_id;
        try {
            foreach ($version_ids as $version_id) {
                $this->setAnalysisPhpVersion($version_id);
                $this->consolidateVersion();
            }
        } finally {
            $this->setAnalysisPhpVersion($analysis_php_version_id);
        }
    }

    /**
     * Whether a run wrote to the directory since it was last consolidated: it has a loose record, or the temporary
     * file of a writer that died
     */
    private static function hasNewFiles(string $dir): bool
    {
        foreach (new DirectoryIterator($dir) as $f) {
            $name = $f->getFilename();
            if ($f->isFile()
                && (str_ends_with($name, self::TEMP_SUFFIX) || (strlen($name) === 32 && ctype_xdigit($name)))
            ) {
                return true;
            }
        }

        return false;
    }

    private function consolidateVersion(): void
    {
        $dir = $this->open();
        $lock = $this->lock;
        if ($lock === null) {
            return;
        }

        flock($lock, LOCK_UN);
        flock($lock, LOCK_EX);

        $data_file = 'consolidated-' . bin2hex(random_bytes(8)) . '.data';
        $out = fopen($dir . $data_file, 'wb');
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
                $append($record[2], $record[1], $header, $payload);
            }
            unlink($path);
        }

        // Entries of the previous data file that no newer record replaced, in file order
        $previous = null;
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
                $previous = fopen($this->consolidated_path, 'rb');
                Assert::notFalse($previous);
            }
            Assert::eq(stream_copy_to_stream($previous, $out, $length, $previous_offset), $length);
            $add($key, $hash, $length);
        }
        if ($previous !== null) {
            fclose($previous);
        }
        fclose($out);

        $index_path = $dir . self::CONSOLIDATED_INDEX;
        Assert::notFalse(file_put_contents(
            $index_path . '.new',
            $this->serializer->serialize([$data_file, $entries, $dictionary]),
        ));
        Assert::true(rename($index_path . '.new', $index_path));

        if ($this->consolidated_path !== null) {
            unlink($this->consolidated_path);
        }
        $this->consolidated = $entries;
        $this->dictionary = $dictionary;
        $this->consolidated_path = $dir . $data_file;
        $this->consolidated_serializer = $consolidated_zstd ?? $this->serializer;

        flock($lock, LOCK_UN);
        flock($lock, LOCK_SH);
    }

    /**
     * @return Generator<int, string> the paths of the loose records, and removes the temporary files on the way
     */
    private function looseRecordFiles(): Generator
    {
        foreach (new DirectoryIterator($this->open()) as $f) {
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
     * The hash of an entry, which is not necessarily one that getItem() can still load: only the header is read.
     */
    public function getHash(string $key): ?string
    {
        if (isset($this->cache[$key])) {
            return $this->cache[$key][0];
        }

        if (!$this->persistent) {
            return null;
        }

        $path = $this->open() . hash('xxh128', $key);
        $f = self::quietly(static fn(): mixed => fopen($path, 'rb'));
        if ($f !== false) {
            $stat = fstat($f);
            assert($stat !== false);
            $prefix = fread($f, self::RECORD_PREFIX_LENGTH);
            if ($prefix !== false && strlen($prefix) === self::RECORD_PREFIX_LENGTH) {
                /** @var array{1: int, 2: int} $lengths */
                $lengths = unpack('V2', $prefix);
                $length = $lengths[1] + $lengths[2];
                // Reading allocates what it is asked for (before PHP 8.5 whatever the file holds), so a header
                // that declares more than the file has is not read at all
                $header = self::RECORD_PREFIX_LENGTH + $length <= $stat['size']
                    ? stream_get_contents($f, $length)
                    : false;
                if ($header !== false && substr($header, $lengths[1]) === $key) {
                    fclose($f);

                    return substr($header, 0, $lengths[1]);
                }
            }
            fclose($f);
        }

        return $this->consolidated[$key][0] ?? null;
    }

    /**
     * Whether nothing was ever written for these dependencies, this config, this version of Psalm and the analysed PHP
     * version: a read-only cache then computes every item and keeps it in memory
     */
    public function isCold(): bool
    {
        return $this->versions_dir !== null && !is_dir($this->versions_dir . $this->analysis_php_version_id);
    }

    /** Whether contents are stored for the key, even if they are unusable */
    public function hasItem(string $key): bool
    {
        if (isset($this->cache[$key])) {
            return true;
        }

        if (!$this->persistent) {
            return false;
        }

        $dir = $this->open();

        return isset($this->consolidated[$key]) || file_exists($dir . hash('xxh128', $key));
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

        if (!$this->persistent) {
            return null;
        }

        $dir = $this->open();
        $entry = null;
        $from_consolidated = false;
        // A loose record is newer than the consolidated one, so unless the caller knows what it wants,
        // the consolidated one is the fallback.
        if ($hash !== null && isset($this->consolidated[$key]) && $this->consolidated[$key][0] === $hash) {
            $entry = $this->readConsolidated($key, $hash);
            $from_consolidated = $entry !== null;
        }
        if ($entry === null) {
            $entry = self::readRecord($dir . hash('xxh128', $key), 0, null, $key, $hash);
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
     * isn't skipped as a duplicate. The cache is opened first, as opening it reads the consolidated copies.
     */
    public function forgetItem(string $key): void
    {
        if ($this->persistent) {
            $this->open();
        }
        unset($this->cache[$key], $this->consolidated[$key]);
    }

    /**
     * Drops the copy of the item that this process holds in the array, which the caller may have changed in place.
     * The copy on disk is left alone and is read again on demand.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function evictItem(string $key): void
    {
        unset($this->cache[$key]);
    }

    /** @param T $item */
    public function saveItem(string $key, array|object|string $item, ?string $hash = null): void
    {
        $dir = $this->persistent ? $this->open() : null;
        // Assume all threads will store the same contents.
        // If the assumption is wrong, it will get fixed on the next run.
        if ($hash === null) {
            $hash = '';
        } elseif ((isset($this->cache[$key]) && $this->cache[$key][0] === $hash)
            || (isset($this->consolidated[$key]) && $this->consolidated[$key][0] === $hash)
        ) {
            return;
        }
        if ($dir !== null && !$this->read_only) {
            $payload = $this->serializer->serialize($item);
            self::writeEntry(
                $dir . hash('xxh128', $key),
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

                /** @var array{1: int, 2: int, 3: int} $lengths */
                $lengths = unpack('V3', $prefix);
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

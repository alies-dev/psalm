<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Amp\Serialization\Serializer;
use DirectoryIterator;
use Generator;
use Psalm\Config;
use Psalm\Internal\Provider\AnalysisGeneration;
use Psalm\Internal\Provider\CacheGenerationBinding;
use RuntimeException;
use UnexpectedValueException;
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
use function dirname;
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
use function is_link;
use function iterator_to_array;
use function min;
use function mkdir;
use function pack;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function rtrim;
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
use const LOCK_NB;
use const LOCK_SH;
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
 * The entries are in <subdir>/<identity>/ of an analysis generation (see AnalysisGeneration), whose shared lock the
 * cache holds before its own while its directory is open.
 *
 * @internal
 * @template T as array|object|string
 */
final class Cache
{
    public const LOCK_FILE = 'lock';

    /** Changing the format of the records, of the consolidated files or of the directories requires changing this. */
    private const LAYOUT_VERSION = '6';
    private const RECORD_PREFIX_LENGTH = 28;
    private const CONSOLIDATED_INDEX = 'consolidated';
    private const TEMP_SUFFIX = '.tmp';
    private const DICTIONARY_SAMPLES = 14;
    private const DICTIONARY_SAMPLE_LENGTH = 8192;
    /** The dictionary is built again when the records are this many times what it was built for */
    private const DICTIONARY_REBUILD_FACTOR = 4;

    /** The directory of the generations (see AnalysisGeneration::root()); null in memory */
    private readonly ?string $generation_root;

    /** <subdir>/<identity>/, the directory of the entries in a generation */
    private readonly string $entries_dir;

    private PluginActivation $activation;

    /** Chooses the generation of each scope for the providers the cache belongs to, see attachGeneration() */
    private ?CacheGenerationBinding $binding = null;

    /** Whether the entries hold custom taint bits, which only the codebase bound to the registry may persist */
    private bool $taint_bearing = false;

    /** Whether the entries of the scope stay in memory because the binding chose no generation */
    private bool $detached = false;

    /** The directory of the entries of the scope; null until open() makes it */
    private ?string $dir = null;

    private int $analysis_php_version_id = PHP_VERSION_ID;

    private readonly Serializer $serializer;

    /** @var array<string, list{string, T}> */
    private array $cache = [];

    /** @var array<string, list{string, T}> Disk hits for the active read-only generation. */
    private array $read_only_disk_cache = [];

    /**
     * Entries that exist only in memory for inactive PHP versions.
     *
     * @var array<int, array<string, list{string, T}>>
     */
    private array $cache_by_version = [];

    /**
     * The key of the activation that a provisional one followed, its analysed PHP version and its in-memory entries
     *
     * @var array{string, int, array<string, list{string, T}>, array<int, array<string, list{string, T}>>}|null
     */
    private ?array $set_aside = null;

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

    /** @var resource|null the lock of the generation, see AnalysisGeneration */
    private mixed $generation_lock = null;

    private readonly bool $arrayCache;

    private readonly bool $read_only;

    public function __construct(
        Config $config,
        string $subdir,
        array $dependencies = [],
        CacheMode $mode = CacheMode::Persistent,
        string $composer_lock = '',
    ) {
        $this->serializer = $config->getCacheSerializer();
        $this->consolidated_serializer = $this->serializer;
        $this->arrayCache = $config->array_cache;
        $this->read_only = $mode === CacheMode::ReadOnly;
        $this->activation = PluginActivation::none();
        $this->generation_root = AnalysisGeneration::root($config, $composer_lock, $mode);

        $hash = hash_init('xxh128');
        foreach ($dependencies as $dep) {
            hash_update($hash, (string) $dep);
            hash_update($hash, "\0");
        }
        hash_update($hash, self::LAYOUT_VERSION);

        $this->entries_dir = $subdir . DIRECTORY_SEPARATOR . hash_final($hash) . DIRECTORY_SEPARATOR;
    }

    /**
     * Makes the binding choose the generation of each scope, instead of the generation of its activation and analysed
     * PHP version. A null generation keeps the entries of the scope in memory.
     *
     * @param bool $taint_bearing whether the entries hold custom taint bits
     * @return array{string, bool}|null the directory of the generations and whether the cache only reads them, or null
     *     when the cache keeps its entries in memory
     * @psalm-capabilities read-props|write-this-props
     */
    public function attachGeneration(CacheGenerationBinding $binding, bool $taint_bearing): ?array
    {
        $this->binding = $binding;
        $this->taint_bearing = $taint_bearing;

        return $this->generation_root === null ? null : [$this->generation_root, $this->read_only];
    }

    /**
     * Makes the cache read and write the entries of the plugins and hooks of the analysis. The entries of another
     * activation are not used, including those in memory. A provisional activation sets the entries in memory of the
     * activation before it aside, which the activation that ends it takes back if it has the same key.
     */
    public function activate(PluginActivation $activation): void
    {
        if ($activation->provisional && !$this->activation->provisional) {
            $this->set_aside = [
                $this->activation->key,
                $this->analysis_php_version_id,
                $this->cache,
                $this->cache_by_version,
            ];
        }

        if ($activation->key !== $this->activation->key) {
            $this->close();
            if (!$activation->provisional && $this->set_aside !== null && $this->set_aside[0] === $activation->key) {
                [, $version_id, $cache, $this->cache_by_version] = $this->set_aside;
                $this->cache_by_version[$version_id] = $cache;
                $this->cache = $this->cache_by_version[$this->analysis_php_version_id] ?? [];
                unset($this->cache_by_version[$this->analysis_php_version_id]);
            } else {
                $this->cache = [];
                $this->cache_by_version = [];
            }
        }

        if (!$activation->provisional) {
            $this->set_aside = null;
        }
        $this->activation = $activation;
        // the generation may have another resolution with an activation that is no longer provisional
        $this->detached = false;
    }

    /**
     * Recognizes a version directory even before its first writer has created the lock.
     *
     * @psalm-pure
     */
    public static function isVersionDirectory(string $dir): bool
    {
        $identity = basename(dirname($dir));

        return ctype_digit(basename($dir)) && strlen($identity) === 32 && ctype_xdigit($identity);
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

        // the entries a writable directory holds are on disk, the others only in memory
        if ($this->dir === null || $this->read_only) {
            $this->cache_by_version[$this->analysis_php_version_id] = $this->cache;
            $this->cache = $this->cache_by_version[$analysis_php_version_id] ?? [];
            unset($this->cache_by_version[$analysis_php_version_id]);
        }
        $this->analysis_php_version_id = $analysis_php_version_id;
        $this->close();
        $this->detached = false;
    }

    private function close(): void
    {
        // Another process can clear the generation once we release its guard.
        if ($this->read_only) {
            $this->read_only_disk_cache = [];
        } elseif ($this->dir !== null) {
            $this->cache = [];
        }

        if ($this->lock !== null) {
            $lock = $this->lock;
            $this->lock = null;
            fclose($lock);
        }
        if ($this->generation_lock !== null) {
            $lock = $this->generation_lock;
            $this->generation_lock = null;
            fclose($lock);
        }
        $this->dir = null;
        $this->consolidated = [];
        $this->consolidated_path = null;
        $this->consolidated_serializer = $this->serializer;
        $this->dictionary = null;
    }

    /**
     * The directory of the entries of the scope, which it opens on first use, or null if they stay in memory. The
     * caches are opened late because they exist before the analysis knows its PHP version and its plugins.
     */
    private function disk(): ?string
    {
        if ($this->dir !== null) {
            return $this->dir;
        }
        if ($this->detached || $this->generation_root === null || $this->activation->digest === null) {
            return null;
        }

        $generation = $this->binding !== null
            ? $this->binding->resolve($this->taint_bearing)
            : AnalysisGeneration::path(
                $this->generation_root,
                $this->activation->digest,
                $this->analysis_php_version_id,
            );
        if ($generation === null) {
            $this->detached = true;

            return null;
        }

        return $this->open($generation);
    }

    /**
     * Opens the directory of the entries in the generation, under the shared lock of the generation and then its
     * own. A writable cache creates the directory.
     */
    private function open(string $generation): string
    {
        $dir = $generation . $this->entries_dir;
        if ($this->read_only) {
            // The locks keep maintenance from replacing or removing data files under the reader.
            $this->generation_lock = self::sharedLockIfExists($generation . self::LOCK_FILE);
            $this->lock = self::sharedLockIfExists($dir . self::LOCK_FILE);
        } else {
            if (!is_dir($dir)) {
                error_clear_last();
                // Another process may create the directory between the check and mkdir() (#4483)
                if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
                    $reason = error_get_last()['message'] ?? null;
                    throw new RuntimeException(
                        'Failed to create ' . $dir . ' cache directory' . ($reason !== null ? ": $reason" : ''),
                    );
                }
            }

            $this->generation_lock = self::lock($generation . self::LOCK_FILE, LOCK_SH);
            $this->lock = self::lock($dir . self::LOCK_FILE, LOCK_SH);
        }
        $this->dir = $dir;
        $this->readIndex($dir);

        return $dir;
    }

    /** @return resource|null */
    private static function sharedLockIfExists(string $path): mixed
    {
        $lock = is_file($path) ? self::quietly(static fn() => fopen($path, 'r')) : false;
        if ($lock === false) {
            return null;
        }
        flock($lock, LOCK_SH);

        return $lock;
    }

    /**
     * Creates the lock file if needed, and locks it. With LOCK_NB, null means that another process holds a lock that
     * conflicts.
     *
     * @return resource|null
     */
    private static function lock(string $path, int $operation): mixed
    {
        if (is_link($path)) {
            throw new RuntimeException('Cache lock is a symbolic link ' . $path);
        }
        error_clear_last();
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            $reason = error_get_last()['message'] ?? null;
            throw new RuntimeException('Could not open cache lock ' . $path . ($reason === null ? '' : ': ' . $reason));
        }
        if (!flock($lock, $operation, $would_block)) {
            fclose($lock);
            if ($would_block === 1) {
                return null;
            }
            throw new RuntimeException('Could not acquire cache lock ' . $path);
        }

        return $lock;
    }

    private function readIndex(string $dir): void
    {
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
    }

    /**
     * Moves every entry into a single data file, so that the cache is a handful of files rather than
     * one per entry, and so that a process only reads the entries it asks for. With zstd the records of the data
     * file are compressed with a dictionary, which the index holds. It consolidates the entries of every generation of
     * the configuration, without loading any plugin. It skips a generation that `--clear-cache` is clearing, entries
     * that a run has open, and entries with nothing new.
     */
    public function consolidate(): void
    {
        if ($this->generation_root === null || $this->read_only || !is_dir($this->generation_root)) {
            return;
        }

        $this->close();
        // not glob(), which would read wildcards in the path of the cache directory
        foreach (new DirectoryIterator($this->generation_root) as $activation) {
            $name = $activation->getFilename();
            if (strlen($name) !== 32 || !ctype_xdigit($name) || $activation->isLink() || !$activation->isDir()) {
                continue;
            }

            foreach (new DirectoryIterator($activation->getPathname()) as $version) {
                if (!ctype_digit($version->getFilename()) || $version->isLink() || !$version->isDir()) {
                    continue;
                }

                $generation = $version->getPathname() . DIRECTORY_SEPARATOR;
                $dir = $generation . $this->entries_dir;
                if (!is_dir($dir) || is_link(rtrim($dir, DIRECTORY_SEPARATOR))) {
                    continue;
                }

                $generation_lock = self::lock($generation . self::LOCK_FILE, LOCK_SH | LOCK_NB);
                if ($generation_lock === null) {
                    continue;
                }
                try {
                    $lock = self::lock($dir . self::LOCK_FILE, LOCK_EX | LOCK_NB);
                    if ($lock === null) {
                        continue;
                    }
                    try {
                        if (self::hasNewFiles($dir)) {
                            $this->readIndex($dir);
                            $this->consolidateVersion($dir);
                        }
                    } finally {
                        $this->close();
                        fclose($lock);
                    }
                } finally {
                    fclose($generation_lock);
                }
            }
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

    private function consolidateVersion(string $dir): void
    {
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
        $loose = self::looseRecordFiles($dir);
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
    }

    /**
     * @return Generator<int, string> the paths of the loose records, and removes the temporary files on the way
     */
    private static function looseRecordFiles(string $dir): Generator
    {
        foreach (new DirectoryIterator($dir) as $f) {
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
        $cached_hash = $this->cache[$key][0] ?? $this->read_only_disk_cache[$key][0] ?? null;
        if ($cached_hash !== null) {
            return $cached_hash;
        }

        $dir = $this->disk();
        if ($dir === null) {
            return null;
        }

        $path = $dir . hash('xxh128', $key);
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
     * Whether no entries have been written for this cache, or maintenance has cleared them.
     */
    public function isCold(): bool
    {
        $dir = $this->disk();
        if ($dir === null) {
            return false;
        }

        if (!is_dir($dir)) {
            return true;
        }
        if (is_file($dir . self::CONSOLIDATED_INDEX)) {
            return false;
        }

        try {
            return !self::quietly(static fn(): bool => self::hasNewFiles($dir));
        } catch (UnexpectedValueException) {
            // A searchable directory can still contain readable entries even if we cannot list them.
            return false;
        }
    }

    /** Whether contents are stored for the key, even if they are unusable */
    public function hasItem(string $key): bool
    {
        if (isset($this->cache[$key]) || isset($this->read_only_disk_cache[$key])) {
            return true;
        }

        $dir = $this->disk();
        if ($dir === null) {
            return false;
        }

        return isset($this->consolidated[$key]) || file_exists($dir . hash('xxh128', $key));
    }

    /** @return T|null */
    public function getItem(string $key, ?string $hash = ''): array|object|string|null
    {
        $combined = $this->cache[$key] ?? $this->read_only_disk_cache[$key] ?? null;
        if ($combined !== null && ($hash === null || $combined[0] === $hash)) {
            return $combined[1];
        }

        $dir = $this->disk();
        if ($dir === null) {
            return null;
        }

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
        if ($this->arrayCache) {
            if (!$this->read_only) {
                $this->cache[$key] = [$entry[1], $content];
            } elseif ($combined === null) {
                $this->read_only_disk_cache[$key] = [$entry[1], $content];
            }
        }

        return $content;
    }

    /**
     * Drops the item from memory, the consolidated copy included, so that the next saveItem() with the same hash
     * isn't skipped as a duplicate. The cache is opened first, as opening it reads the consolidated copies.
     */
    public function forgetItem(string $key): void
    {
        $this->disk();
        unset($this->cache[$key], $this->read_only_disk_cache[$key], $this->consolidated[$key]);
    }

    /**
     * Drops the copy of the item that this process holds in the array, which the caller may have changed in place.
     * The copy on disk is left alone and is read again on demand.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function evictItem(string $key): void
    {
        unset($this->cache[$key], $this->read_only_disk_cache[$key]);
    }

    /** @param T $item */
    public function saveItem(string $key, array|object|string $item, ?string $hash = null): void
    {
        $dir = $this->disk();
        // Assume all threads will store the same contents.
        // If the assumption is wrong, it will get fixed on the next run.
        if ($hash === null) {
            $hash = '';
        } elseif ((isset($this->cache[$key]) && $this->cache[$key][0] === $hash)
            || (!$this->read_only && isset($this->consolidated[$key]) && $this->consolidated[$key][0] === $hash)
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
        if ($this->read_only) {
            unset($this->read_only_disk_cache[$key]);
        }
        if ($dir === null || $this->read_only || $this->arrayCache) {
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

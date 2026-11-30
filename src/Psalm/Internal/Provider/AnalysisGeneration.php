<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Type\TaintKind;
use RuntimeException;
use Throwable;

use function clearstatcache;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function flock;
use function fopen;
use function hash;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function scandir;
use function serialize;
use function str_ends_with;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const LOCK_SH;
use const PHP_INT_SIZE;
use const SCANDIR_SORT_NONE;

/**
 * The directory <cache>/analysis/<identity>/<plugin activation>/<analysed PHP version>/ of the results of one kind of
 * analysis: the entries of every cache, the custom taint registry that names the taint bits these entries hold, and
 * the marker of the last full run. A process holds the shared lock of its `lock` file from before it opens the registry
 * until it releases this object; `--clear-cache` locks it exclusively, without waiting, and keeps the file.
 *
 * @internal
 */
final class AnalysisGeneration
{
    public const DIRECTORY = 'analysis';
    public const REGISTRY = 'custom_taints';

    /** Changing what the identity covers, or what a generation holds, requires changing this */
    private const LAYOUT_VERSION = '1';
    private const GOOD_RUN = 'good_run';

    /** @var resource|null the shared lock of the generation, which it holds until it is released */
    private mixed $guard;

    /**
     * @param resource $guard
     */
    private function __construct(
        public readonly string $directory,
        public readonly bool $read_only,
        public readonly CustomTaintRegistry $registry,
        mixed $guard,
    ) {
        $this->guard = $guard;
    }

    /**
     * The directory of the generations of a configuration, or null when the caches keep their entries in memory. The
     * identity covers what decides the meaning of every entry: the configuration, the installed packages, the built-in
     * taints and the width of the bits that hold them, and the serializer.
     */
    public static function root(Config $config, string $composer_lock, CacheMode $mode): ?string
    {
        $cache_directory = $mode->getDirectory($config);
        if ($cache_directory === null) {
            return null;
        }

        $serializer = $config->getCacheSerializer();
        $identity = hash('xxh128', serialize([
            self::LAYOUT_VERSION,
            $config->computeHash(),
            $composer_lock,
            TaintKind::TAINT_NAMES,
            PHP_INT_SIZE,
            $serializer->serialize($serializer),
        ]));

        return $cache_directory . DIRECTORY_SEPARATOR . self::DIRECTORY . DIRECTORY_SEPARATOR
            . $identity . DIRECTORY_SEPARATOR;
    }

    /** @psalm-pure */
    public static function path(string $root, string $activation_digest, int $analysis_php_version_id): string
    {
        return $root . $activation_digest . DIRECTORY_SEPARATOR . $analysis_php_version_id . DIRECTORY_SEPARATOR;
    }

    /**
     * Takes the shared lock of the generation, then establishes its registry: a generation without entries gets an
     * empty one, a generation with entries must have one. A read-only process creates nothing: it gets null for a
     * generation that has no registry and no entries, and pins the registry it finds.
     *
     * A writer creates the lock of the registry before the registry, and the registry before any entry. A read-only
     * process decides under that lock whether the generation is cold; without the lock, only if it is still missing
     * once no entry is found, as a writer may enter the generation meanwhile.
     *
     * @throws RuntimeException if the generation can't be locked, or if its registry is missing beside entries or is
     *     invalid
     */
    public static function enter(string $directory, bool $read_only): ?self
    {
        $guard = self::lockGuard($directory, $read_only);
        if ($guard === null) {
            return null;
        }

        try {
            $registry = self::openRegistry($directory, $read_only);
        } catch (Throwable $e) {
            fclose($guard);
            throw $e;
        }
        if ($registry === null) {
            fclose($guard);

            return null;
        }

        return new self($directory, $read_only, $registry, $guard);
    }

    /** @psalm-mutation-free */
    public function getGoodRunPath(): string
    {
        return $this->directory . self::GOOD_RUN;
    }

    /**
     * Releases the lock. A forked worker that has it too doesn't release it for the process that runs the analysis:
     * the lock goes once no process has it open.
     */
    public function __destruct()
    {
        if ($this->guard !== null) {
            fclose($this->guard);
            $this->guard = null;
        }
    }

    /**
     * Opens the lock of the generation, which a writer creates, and takes it shared
     *
     * @return resource|null null for a read-only process if the generation has no lock
     */
    private static function lockGuard(string $directory, bool $read_only): mixed
    {
        $guard_path = $directory . Cache::LOCK_FILE;
        if (is_link($guard_path)) {
            throw new RuntimeException('Cache lock is a symbolic link ' . $guard_path);
        }

        error_clear_last();
        if ($read_only) {
            if (!is_file($guard_path)) {
                return null;
            }
            $guard = @fopen($guard_path, 'r');
        } else {
            if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new RuntimeException(
                    'Failed to create cache generation ' . $directory . ': ' . (error_get_last()['message'] ?? ''),
                );
            }
            $guard = @fopen($guard_path, 'c');
        }
        if ($guard === false) {
            throw new RuntimeException(
                'Could not open cache lock ' . $guard_path . ': ' . (error_get_last()['message'] ?? ''),
            );
        }
        if (!flock($guard, LOCK_SH)) {
            fclose($guard);
            throw new RuntimeException('Could not acquire cache lock ' . $guard_path);
        }

        return $guard;
    }

    /**
     * The registry of the generation, or null for a read-only process if the generation was never written
     *
     * @throws RuntimeException if the registry is missing beside entries, or is invalid
     */
    private static function openRegistry(string $directory, bool $read_only): ?CustomTaintRegistry
    {
        $has_entries = static fn(): bool => self::hasEntries($directory);
        if ($read_only) {
            $registry_lock = $directory . self::REGISTRY . '.lock';
            while (!is_file($registry_lock)) {
                $has = $has_entries();
                clearstatcache(true, $registry_lock);
                if (is_file($registry_lock)) {
                    // a writer entered the generation during the witness
                    continue;
                }
                if ($has) {
                    throw new RuntimeException(
                        'The cache generation ' . $directory . ' has entries but no custom taint registry:'
                        . ' run Psalm with --clear-cache',
                    );
                }

                return null;
            }
        }

        $registry = new CustomTaintRegistry($directory . self::REGISTRY, $read_only);

        return $registry->initialize($has_entries) === null ? null : $registry;
    }

    /**
     * Whether anything but locks is in the generation: an entry of a cache, even one cut short, or a marker. Leaving
     * a registry out after entries were written would give their taint bits other names.
     */
    private static function hasEntries(string $directory): bool
    {
        $entries = @scandir($directory, SCANDIR_SORT_NONE);
        if ($entries === false) {
            throw new RuntimeException('Could not list cache generation ' . $directory);
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === Cache::LOCK_FILE) {
                continue;
            }

            $path = $directory . $entry;
            if (is_dir($path) && !is_link($path)) {
                if (self::hasEntries($path . DIRECTORY_SEPARATOR)) {
                    return true;
                }
                continue;
            }

            // the lock of the registry, and the temporary file of a process that died while it published the registry
            if (str_starts_with($entry, self::REGISTRY . '.')
                && ($entry === self::REGISTRY . '.lock' || str_ends_with($entry, '.tmp'))
            ) {
                continue;
            }

            return true;
        }

        return false;
    }
}

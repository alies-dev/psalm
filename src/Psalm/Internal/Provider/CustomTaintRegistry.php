<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Psalm\Type\TaintKind;
use RuntimeException;

use function basename;
use function count;
use function dirname;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function hash;
use function in_array;
use function is_array;
use function scandir;
use function serialize;
use function str_starts_with;
use function substr;
use function unserialize;

use const LOCK_EX;
use const LOCK_SH;
use const PHP_INT_SIZE;
use const SCANDIR_SORT_NONE;

/**
 * One canonical name to bit map for a cache generation. Callers hold the generation's lifetime lock while
 * using this registry and its artifacts. The sibling lock serializes map updates without locking the file
 * that is replaced by rename.
 *
 * @internal
 */
final class CustomTaintRegistry
{
    private const MAX_COUNT = PHP_INT_SIZE * 8 - 1;
    private const CHECKSUM_LENGTH = 16;

    /** @var array<array-key, int>|null */
    private ?array $known = null;

    /** @var resource|null Keeps the disk prefix fixed for the lifetime of a read-only session. */
    private mixed $read_lock = null;

    public function __construct(private readonly string $path, private readonly bool $read_only = false)
    {
    }

    /** @psalm-mutation-free */
    public function isReadOnly(): bool
    {
        return $this->read_only;
    }

    /**
     * Establishes the registry before any generation artifacts are read or written. The witness runs under
     * the registry lock only if the file is missing; it must reject reuse if any eligible artifacts survive.
     * A read-only caller must use an existing registry and retain this object until it has finished using disk
     * artifacts. A cold read-only caller that cannot pin an existing registry must use memory instead: it gets null
     * when the registry is missing and the witness finds no artifacts, both decided under the registry lock.
     *
     * @param Closure():bool $has_eligible_artifacts
     * @return array<array-key, int>|null null only for a cold read-only caller
     */
    public function initialize(Closure $has_eligible_artifacts): ?array
    {
        if ($this->known !== null) {
            return $this->snapshot();
        }

        $lock = $this->openLock($this->read_only ? 'rb' : 'c+b', LOCK_SH);
        try {
            $contents = @file_get_contents($this->path);
            if ($contents === false && $this->read_only && $this->isAbsent() && !$has_eligible_artifacts()) {
                return null;
            }
            if ($contents !== false || $this->read_only || !$this->isAbsent()) {
                $map = $this->validate($contents);
                if ($this->read_only) {
                    $this->read_lock = $lock;
                    $lock = null;
                }

                return $this->known = $map;
            }
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }

        $lock = $this->openLock('r+b', LOCK_EX);
        try {
            $contents = @file_get_contents($this->path);
            if ($contents === false && $this->isAbsent() && !$has_eligible_artifacts()) {
                $this->publish([]);
                return $this->known = [];
            }

            return $this->known = $this->validate($contents);
        } finally {
            fclose($lock);
        }
    }

    /** @return array<array-key, int> */
    public function snapshot(): array
    {
        if ($this->known === null) {
            throw new RuntimeException('The custom taint registry has not been initialized');
        }
        if ($this->read_lock !== null) {
            return $this->known;
        }

        $lock = $this->openLock('rb', LOCK_SH);
        try {
            return $this->known = $this->validate(@file_get_contents($this->path));
        } finally {
            fclose($lock);
        }
    }

    /**
     * Returns the reservation and current map. A null bit means the registry is full, not that I/O failed.
     *
     * @return array{bit: int|null, map: array<array-key, int>}
     */
    public function reserve(string $name): array
    {
        if ($this->known === null || $this->read_only) {
            throw new RuntimeException('A writable, initialized custom taint registry is required');
        }
        if (!self::isCanonical($name)) {
            throw new RuntimeException("Not a canonical custom taint name: $name");
        }

        $map = $this->snapshot();
        $bit = $map[$name] ?? null;
        if ($bit !== null || TaintKind::BUILTIN_TAINT_COUNT + count($map) >= self::MAX_COUNT) {
            return ['bit' => $bit, 'map' => $map];
        }

        $lock = $this->openLock('r+b', LOCK_EX);
        try {
            $map = $this->validate(@file_get_contents($this->path));
            $bit = $map[$name] ?? null;
            $next = TaintKind::BUILTIN_TAINT_COUNT + count($map);
            if ($bit === null && $next < self::MAX_COUNT) {
                $bit = 1 << $next;
                $map[$name] = $bit;
                $this->publish($map);
            }

            $this->known = $map;
            return ['bit' => $bit, 'map' => $map];
        } finally {
            fclose($lock);
        }
    }

    /**
     * Takes the custom taints a codebase registered before it knew its generation. Each must have the bit the registry
     * gives its name, or else the next bit after those of the registry, which a writable registry then records. Null,
     * with nothing recorded, if a taint has another bit or an alias of the codebase is a name of the registry.
     *
     * Only a registry that gets new names takes the exclusive lock: adopting known names doesn't wait for a read-only
     * session that pins the registry.
     *
     * @param array<int, string> $registered the names of the custom taints by bit, in the order they were registered
     * @param list<string> $aliases
     * @return array<array-key, int>|null the current map
     */
    public function adopt(array $registered, array $aliases): ?array
    {
        if ($this->known === null) {
            throw new RuntimeException('The custom taint registry has not been initialized');
        }

        $map = $this->snapshot();
        $merged = self::merge($map, $registered, $aliases);
        if ($merged === null) {
            return null;
        }
        // the taints that are not in a pinned map stay those of the process
        if ($this->read_only || count($merged) === count($map)) {
            return $map;
        }

        $lock = $this->openLock('r+b', LOCK_EX);
        try {
            $map = $this->validate(@file_get_contents($this->path));
            $this->known = $map;
            $merged = self::merge($map, $registered, $aliases);
            if ($merged === null) {
                return null;
            }
            if (count($merged) !== count($map)) {
                $this->publish($merged);
            }

            return $this->known = $merged;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param array<array-key, int> $map
     * @param array<int, string> $registered
     * @param list<string> $aliases
     * @return array<array-key, int>|null
     * @psalm-pure
     */
    private static function merge(array $map, array $registered, array $aliases): ?array
    {
        foreach ($aliases as $alias) {
            if (isset($map[$alias])) {
                return null;
            }
        }

        $next = TaintKind::BUILTIN_TAINT_COUNT;
        foreach ($registered as $bit => $name) {
            if ($bit !== 1 << $next || !self::isCanonical($name)) {
                return null;
            }
            $known = $map[$name] ?? null;
            if ($known === null) {
                // another name has the bit
                if ($next < TaintKind::BUILTIN_TAINT_COUNT + count($map)) {
                    return null;
                }
                $map[$name] = $bit;
            } elseif ($known !== $bit) {
                return null;
            }
            ++$next;
        }

        return $map;
    }

    /**
     * @param 'rb'|'r+b'|'c+b' $mode
     * @return resource
     */
    private function openLock(string $mode, int $operation)
    {
        $lock = @fopen($this->path . '.lock', $mode);
        if ($lock === false) {
            throw new RuntimeException("Could not open custom taint registry lock for {$this->path}");
        }
        if (!@flock($lock, $operation)) {
            fclose($lock);
            throw new RuntimeException("Could not lock custom taint registry {$this->path}");
        }

        return $lock;
    }

    private function isAbsent(): bool
    {
        // A failed read can mean an existing but unreadable file. Only an observed absence allows initialization.
        $entries = @scandir(dirname($this->path), SCANDIR_SORT_NONE);
        return $entries !== false && !in_array(basename($this->path), $entries, true);
    }

    /** @param array<array-key, int> $map */
    private function publish(array $map): void
    {
        $payload = serialize($map);
        AtomicCacheFile::replace($this->path, hash('xxh128', $payload, true) . $payload);
    }

    /** @return array<array-key, int> */
    private function validate(string|false $contents): array
    {
        if ($contents === false) {
            throw new RuntimeException("Missing or unreadable custom taint registry {$this->path}");
        }

        $payload = substr($contents, self::CHECKSUM_LENGTH);
        if (substr($contents, 0, self::CHECKSUM_LENGTH) !== hash('xxh128', $payload, true)) {
            throw new RuntimeException("Corrupt custom taint registry {$this->path}");
        }

        $map = @unserialize($payload, ['allowed_classes' => false]);
        if (!is_array($map) || serialize($map) !== $payload) {
            throw new RuntimeException("Invalid custom taint registry {$this->path}");
        }

        $next = TaintKind::BUILTIN_TAINT_COUNT;
        foreach ($map as $name => $bit) {
            if (!self::isCanonical((string) $name) || $next >= self::MAX_COUNT || $bit !== (1 << $next)) {
                throw new RuntimeException("Invalid custom taint assignment in {$this->path}");
            }
            ++$next;
        }
        foreach ($this->known ?? [] as $name => $bit) {
            if (($map[$name] ?? null) !== $bit) {
                throw new RuntimeException("Custom taint registry {$this->path} lost an existing assignment");
            }
        }

        /** @var array<array-key, int> $map */
        return $map;
    }

    /** @psalm-pure */
    private static function isCanonical(string $name): bool
    {
        return $name !== '' && $name !== 'none' && !isset(TaintKind::TAINT_NAMES[$name])
            && !str_starts_with($name, '~') && !str_starts_with($name, '(');
    }
}

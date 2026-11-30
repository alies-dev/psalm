<?php

declare(strict_types=1);

namespace Psalm\Internal;

use function hash;
use function str_starts_with;

/**
 * The plugins and hooks an analysis runs with, which the results in its caches depend on (see
 * Config::getPluginActivation())
 *
 * @internal
 * @psalm-immutable
 */
final class PluginActivation
{
    /**
     * @param string $key tells the results in memory apart
     * @param ?string $digest the directory of the results on disk, 32 hexadecimal digits; null when they stay in memory
     * @param bool $provisional whether the plugins are yet to be registered: the caches set the results in memory of
     *     the activation before aside, and take them back if the plugins turn out to be the same
     */
    private function __construct(
        public readonly string $key,
        public readonly ?string $digest,
        public readonly bool $provisional = false,
    ) {
    }

    /** @psalm-pure */
    public static function none(): self
    {
        $digest = hash('xxh128', '');

        return new self($digest, $digest);
    }

    /** @psalm-pure */
    public static function trusted(string $identity): self
    {
        $digest = hash('xxh128', $identity);

        return new self($digest, $digest);
    }

    /**
     * The bytes some plugin code was loaded from are not known. A class keeps the code it was loaded with for the
     * rest of the process, so the results stay in memory, and the analyses of the process with the same classes
     * share them.
     *
     * @psalm-pure
     */
    public static function memory(string $identity): self
    {
        return new self(hash('xxh128', "memory\0" . $identity), null);
    }

    /**
     * For the scan of the preloaded stubs, which comes before the plugins are registered: its results are kept apart
     * from those of the analysis, whose changed files a diff run looks for, and from those of any other activation
     *
     * @param self $hooks the activation of the hooks registered when the scan runs
     * @psalm-pure
     */
    public static function preload(self $hooks): self
    {
        return new self(
            "preload\0" . $hooks->key,
            $hooks->digest === null ? null : hash('xxh128', "preload\0" . $hooks->digest),
            true,
        );
    }

    /** @psalm-mutation-free */
    public function asProvisional(): self
    {
        return new self($this->key, $this->digest, true);
    }

    /**
     * Whether this is the activation of the scan of the preloaded stubs (see preload())
     *
     * @psalm-mutation-free
     */
    public function isPreload(): bool
    {
        return str_starts_with($this->key, "preload\0");
    }
}

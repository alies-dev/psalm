<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use RuntimeException;
use WeakReference;

/**
 * Lets the caches of a Providers ask it for the generation of their scope without keeping it alive: the providers own
 * the caches, so a strong reference back would hold their locks until the cycle is collected.
 *
 * @internal
 */
final class CacheGenerationBinding
{
    /**
     * @param WeakReference<Providers> $providers
     * @psalm-mutation-free
     */
    public function __construct(private readonly WeakReference $providers)
    {
    }

    /**
     * See Providers::resolveGeneration()
     *
     * @throws RuntimeException if the providers were released while the cache is still in use
     */
    public function resolve(bool $taint_bearing): ?string
    {
        $providers = $this->providers->get();
        if ($providers === null) {
            throw new RuntimeException('A cache was used after the providers it belongs to were released');
        }

        return $providers->resolveGeneration($taint_bearing);
    }
}

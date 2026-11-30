<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Internal\CacheMode;
use Psalm\Internal\PluginActivation;
use WeakReference;

use function file_exists;

/**
 * Records the last full run in the analysis generation of its results, which a later run with `--diff` compares the
 * project against.
 *
 * @internal
 */
class ProjectCacheProvider
{
    private CacheMode $mode = CacheMode::Persistent;

    /**
     * Whether the results of the analysis may outlive the process: not when they are kept in memory, nor before the
     * plugins of the analysis are registered
     */
    private bool $persists_results = true;

    /**
     * @var WeakReference<AnalysisGeneration>|null the generation of the analysis, while it is the scope of the caches
     *     (see Providers). The marker is read and written only while the generation, and so its lock, is alive: a
     *     cleared cache gets no marker from a provider that outlived the run.
     */
    private ?WeakReference $generation = null;

    public function __construct(CacheMode $mode = CacheMode::Persistent)
    {
        $this->mode = $mode;
    }

    /** @psalm-external-mutation-free */
    public function setPluginActivation(PluginActivation $activation): void
    {
        $this->persists_results = $activation->digest !== null && !$activation->provisional;
    }

    /** @internal */
    public function setGeneration(?AnalysisGeneration $generation): void
    {
        $this->generation = $generation === null ? null : WeakReference::create($generation);
    }

    public function canDiffFiles(): bool
    {
        $generation = $this->generation?->get();

        return $generation !== null && file_exists($generation->getGoodRunPath());
    }

    /**
     * Replaces the marker in one step. Its time is when the run started: a file changed during the run is newer.
     */
    public function processSuccessfulRun(float $start_time, string $psalm_version): void
    {
        if ($this->mode !== CacheMode::Persistent || !$this->persists_results) {
            return;
        }
        // holds the lock of the generation until the marker is written
        $generation = $this->generation?->get();
        if ($generation === null || $generation->read_only) {
            return;
        }

        self::publishGoodRun($generation->getGoodRunPath(), $start_time, $psalm_version);
    }

    /** @internal */
    public static function publishGoodRun(string $path, float $start_time, string $psalm_version): void
    {
        AtomicCacheFile::replace($path, $psalm_version, (int) $start_time);
    }
}

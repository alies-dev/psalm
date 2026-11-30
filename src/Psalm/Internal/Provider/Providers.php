<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\PluginActivation;
use RuntimeException;
use WeakMap;
use WeakReference;

use function fclose;
use function flock;
use function fopen;
use function getmypid;
use function spl_object_id;
use function stream_get_contents;
use function usleep;

use const LOCK_SH;
use const PHP_VERSION_ID;

/**
 * The caches of an analysis use one analysis generation on disk (see AnalysisGeneration): the first one a scope of
 * the analysis enters, which they keep, with its lock, until the providers are released. The scopes of another
 * generation (another analysed PHP version, or other plugins) keep their entries in memory. The preloaded stubs are
 * parsed under an activation of their own: its generation of the same PHP version holds their statements, and no
 * storages.
 *
 * Every codebase on the providers that uses the cached file and class-like storages binds to the custom taint
 * registry of the generation, so that the taint bits are the same for all of them. A codebase whose custom taints
 * can't be those of the registry keeps every result of its analysis in memory: no cache, nor the marker of a full
 * run, holds what it found.
 *
 * @internal
 */
final class Providers
{
    public FileStorageProvider $file_storage_provider;

    public ClassLikeStorageProvider $classlike_storage_provider;

    public StatementsProvider $statements_provider;

    public FileReferenceProvider $file_reference_provider;

    /** The activation the caches use: the one activate() was given, unless the codebase of the analysis is refused */
    private PluginActivation $plugin_activation;

    /** The activation activate() was given */
    private PluginActivation $requested_activation;

    private int $analysis_php_version_id = PHP_VERSION_ID;

    /** The directory of the generations of the caches (see AnalysisGeneration::root()); null if none is on disk */
    private ?string $generation_root = null;

    /** Whether every cache on disk only reads it */
    private bool $read_only = true;

    /** The config of the codebases, which tells whether plugins may still register hooks */
    private ?Config $config = null;

    /** @var WeakReference<Codebase>|null the codebase attached last, which runs the analysis */
    private ?WeakReference $owner = null;

    /** The analysed PHP version of the generations on disk, once one is entered */
    private ?int $disk_version = null;

    /** The generation of the analysis on disk, whose registry the codebases bind to */
    private ?AnalysisGeneration $generation = null;

    /** @var array<string, AnalysisGeneration> the generations of the preloaded stubs, by directory */
    private array $preload_generations = [];

    /** @var array<string, true> the generations a read-only session found never written */
    private array $cold = [];

    /**
     * @var WeakMap<Codebase, PluginActivation> the codebases whose custom taints can't be those of the registry, with
     *     the activation that keeps the results of their analysis in memory
     */
    private WeakMap $refused;

    private readonly int|false $pid;

    public function __construct(
        public FileProvider $file_provider,
        public ?ParserCacheProvider $parser_cache_provider = null,
        ?FileStorageCacheProvider $file_storage_cache_provider = null,
        ?ClassLikeStorageCacheProvider $classlike_storage_cache_provider = null,
        ?FileReferenceCacheProvider $file_reference_cache_provider = null,
        public ?ProjectCacheProvider $project_cache_provider = null,
    ) {
        $this->file_storage_provider = new FileStorageProvider($file_storage_cache_provider);
        $this->classlike_storage_provider = new ClassLikeStorageProvider($classlike_storage_cache_provider);
        $this->statements_provider = new StatementsProvider(
            $file_provider,
            $parser_cache_provider,
        );
        $this->file_reference_provider = new FileReferenceProvider($file_provider, $file_reference_cache_provider);
        $this->plugin_activation = PluginActivation::none();
        $this->requested_activation = $this->plugin_activation;
        $this->refused = new WeakMap();
        $this->pid = getmypid();

        // the caches don't keep the providers, which own them, alive
        $binding = new CacheGenerationBinding(WeakReference::create($this));
        foreach ([
            $parser_cache_provider,
            $file_storage_cache_provider,
            $classlike_storage_cache_provider,
            $file_reference_cache_provider,
        ] as $cache_provider) {
            $location = $cache_provider?->attachGeneration($binding);
            if ($location === null) {
                continue;
            }
            [$root, $read_only] = $location;
            // a cache that writes chooses the directory, and every cache uses it
            if ($this->generation_root === null || ($this->read_only && !$read_only)) {
                $this->generation_root = $root;
            }
            $this->read_only = $this->read_only && $read_only;
        }
    }

    /**
     * Makes the codebase the one that runs the analysis, whose config tells which plugins may still register hooks
     *
     * @internal
     */
    public function attachCodebase(Codebase $codebase): void
    {
        $this->config = $codebase->config;
        $this->owner = WeakReference::create($codebase);
    }

    /**
     * Makes the caches hold the results of the plugins and hooks of the analysis. A null digest means that nothing
     * the analysis produces may be kept beyond the process.
     */
    public function activate(PluginActivation $activation): void
    {
        $this->requested_activation = $activation;
        $this->applyActivation();
    }

    /**
     * Makes the caches use the requested activation, or for the scopes of the analysis of a refused codebase, the
     * activation that keeps its results in memory
     */
    private function applyActivation(): void
    {
        $activation = $this->requested_activation;
        $owner = $this->owner?->get();
        if ($owner !== null && $this->isAnalysisActivation($activation)) {
            $activation = $this->refused[$owner] ?? $activation;
        }

        $this->plugin_activation = $activation;
        $this->project_cache_provider?->setPluginActivation($activation);
        $this->setScope();
    }

    /** @psalm-mutation-free */
    public function getPluginActivation(): PluginActivation
    {
        return $this->plugin_activation;
    }

    /** Makes the caches read and write the entries of the PHP version the code is analysed for, which they depend on */
    public function setAnalysisPhpVersion(int $analysis_php_version_id): void
    {
        $this->analysis_php_version_id = $analysis_php_version_id;
        $this->setScope();
    }

    /**
     * Whether the codebase may use the cached file and class-like storages. In the generation of the analysis the
     * codebase first binds to its registry. If its custom taints can't be those of the registry, the caches keep the
     * results of its analysis in memory from then on: its parser and reference caches too, and its runs publish no
     * marker. ProjectAnalyzer decides this before it reads any cached result.
     *
     * Workers ask the process that runs the analysis, which binds before it forks them (see
     * Codebase::prepareCacheGeneration()): they inherit the binding and the lock of the generation.
     *
     * @internal
     */
    public function admitsStorageCache(Codebase $codebase): bool
    {
        if (isset($this->refused[$codebase])) {
            return false;
        }
        $directory = $this->scopeDirectory();
        if ($directory === null || !$this->isAnalysisScope() || !$this->enter($directory, true)) {
            return true;
        }
        $generation = $this->generation;
        if ($generation === null) {
            return true;
        }

        if ($codebase->isBoundToCustomTaintRegistry($generation->registry)) {
            return true;
        }
        if (getmypid() !== $this->pid) {
            throw new RuntimeException('A worker cannot bind the cache generation of its analysis');
        }
        if ($codebase->bindCustomTaintRegistry($generation->registry)) {
            return true;
        }

        $this->refused[$codebase] = PluginActivation::memory('refused ' . spl_object_id($codebase));
        $this->applyActivation();

        return false;
    }

    /**
     * The directory of the generation of the scope, or null when the cache keeps the entries of the scope in memory.
     * The caches of storages only get the generation of the analysis: the codebases that use them are bound to its
     * registry.
     *
     * @internal
     */
    public function resolveGeneration(bool $taint_bearing): ?string
    {
        $directory = $this->scopeDirectory();
        if ($directory === null) {
            return null;
        }

        $analysis = $this->isAnalysisScope();
        if (!$analysis && ($taint_bearing || !$this->plugin_activation->isPreload())) {
            return null;
        }

        return $this->enter($directory, $analysis) ? $directory : null;
    }

    /** @psalm-mutation-free */
    private function scopeDirectory(): ?string
    {
        $digest = $this->plugin_activation->digest;
        if ($this->generation_root === null || $digest === null) {
            return null;
        }

        return AnalysisGeneration::path($this->generation_root, $digest, $this->analysis_php_version_id);
    }

    /** @psalm-capabilities read-props */
    private function isAnalysisScope(): bool
    {
        return $this->isAnalysisActivation($this->plugin_activation);
    }

    /**
     * Whether the activation is that of the results of the analysis. A provisional activation comes before the
     * plugins are registered: it is the activation the analysis ends with only if no plugin is configured.
     *
     * @psalm-capabilities read-props
     */
    private function isAnalysisActivation(PluginActivation $activation): bool
    {
        return !$activation->provisional
            || (!$activation->isPreload()
                && $activation->digest === PluginActivation::none()->digest
                && $this->config !== null
                && $this->config->getPluginClasses() === []
                && $this->config->plugin_paths === []);
    }

    /**
     * Enters the generation, or returns whether it was entered already. The providers enter one generation of the
     * analysis, and the generations of the preloaded stubs of the same analysed PHP version.
     */
    private function enter(string $directory, bool $analysis): bool
    {
        if ($analysis) {
            if ($this->generation !== null) {
                return $this->generation->directory === $directory;
            }
        } elseif (isset($this->preload_generations[$directory])) {
            return true;
        }
        if (isset($this->cold[$directory])
            || ($this->disk_version !== null && $this->disk_version !== $this->analysis_php_version_id)
        ) {
            return false;
        }
        if (getmypid() !== $this->pid) {
            throw new RuntimeException('A worker cannot enter the cache generation of its analysis');
        }

        $generation = AnalysisGeneration::enter($directory, $this->read_only);
        if ($generation === null) {
            $this->cold[$directory] = true;

            return false;
        }

        $this->disk_version = $this->analysis_php_version_id;
        if ($analysis) {
            $this->generation = $generation;
            $this->project_cache_provider?->setGeneration($generation);
        } else {
            $this->preload_generations[$directory] = $generation;
        }

        return true;
    }

    private function setScope(): void
    {
        $version_id = $this->analysis_php_version_id;
        $activation = $this->plugin_activation;
        $this->parser_cache_provider?->setScope($version_id, $activation);
        $this->file_storage_provider->cache?->setScope($version_id, $activation);
        $this->classlike_storage_provider->cache?->setScope($version_id, $activation);
        $this->file_reference_provider->cache?->setScope($version_id, $activation);

        // the marker of a full run belongs to the generation of the analysis
        $generation = $this->generation;
        if ($generation !== null) {
            $current = $this->isAnalysisScope() && $this->scopeDirectory() === $generation->directory;
            $this->project_cache_provider?->setGeneration($current ? $generation : null);
        }
    }

    public static function safeFileGetContents(string $path): string
    {
        // no readable validation as that must be done in the caller
        $fp = fopen($path, 'r');
        if ($fp === false) {
            return '';
        }
        $max_wait_cycles = 5;
        $has_lock = false;
        while ($max_wait_cycles > 0) {
            if (flock($fp, LOCK_SH)) {
                $has_lock = true;
                break;
            }
            $max_wait_cycles--;
            usleep(50_000);
        }

        if (!$has_lock) {
            fclose($fp);
            throw new RuntimeException('Could not acquire lock for ' . $path);
        }

        $content = stream_get_contents($fp);

        fclose($fp);

        return $content;
    }
}

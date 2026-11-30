<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Amp\Future;
use Amp\Sync\Channel;
use Amp\Sync\ChannelException;
use Override;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeDocblockParser;
use Psalm\Internal\PluginActivation;
use Psalm\Internal\Provider\AnalysisGeneration;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\CustomTaintRegistry;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Tests\Internal\Provider\CountingParserCacheProvider;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Type\TaintKind;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function Amp\Sync\createChannelPair;
use function Amp\async;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;

/**
 * Custom taint types (registered lazily via {@see \Psalm\Codebase::getOrRegisterTaint()}, e.g. from
 * `@psalm-taint-sink`/`@psalm-taint-source` docblocks or plugins) are assigned a bit in registration
 * order, and that bit is baked into the cached file/classlike storage. On a cache hit the defining
 * docblocks are not re-parsed, so the registry of the cache generation names the bits. These tests cover
 * how workers and the processes sharing a generation agree on the bits (see AnalysisGenerationTest for
 * whole runs).
 *
 * `graphql`/`graphql-json` below are arbitrary *custom* taint names (they are deliberately not among the
 * builtin {@see TaintKind::TAINT_NAMES}), standing in for taints a plugin or docblock might introduce.
 *
 * @psalm-import-type TaintRegistrationResult from Codebase
 */
final class CustomTaintCacheTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function tearDown(): void
    {
        RuntimeCaches::clearAll();

        parent::tearDown();
    }

    public function testForkedWorkerRegistersTaintsThroughParentRegistry(): void
    {
        $parent = $this->project_analyzer->getCodebase();

        [$worker_channel, $parent_channel] = $this->taintChannelPair();
        $worker = $this->freshCodebase();
        $worker->setTaintRegistrationChannel($worker_channel);

        $pump = $this->pumpTaintRequests($parent_channel, $parent);

        // The worker never assigns bits itself; each one comes from the parent's single registry.
        $graphql = $worker->getOrRegisterTaint('graphql');
        $graphql_json = $worker->getOrRegisterTaint('graphql-json');

        $this->assertSame(1 << TaintKind::BUILTIN_TAINT_COUNT, $graphql);
        $this->assertSame(1 << (TaintKind::BUILTIN_TAINT_COUNT + 1), $graphql_json);

        // The parent ends up knowing them too, so the taint graph it builds names them.
        $this->assertSame($graphql, $parent->getOrRegisterTaint('graphql'));
        $this->assertSame($graphql_json, $parent->getOrRegisterTaint('graphql-json'));

        $worker_channel->close();
        $pump->await();
    }

    public function testConcurrentWorkersAgreeOnTaintBits(): void
    {
        // This is the case a naive per-worker counter gets wrong: two workers each discover a *different*
        // brand-new taint first, so with independent counters they would assign both the same bit (or the
        // same name two different bits). Routing every registration through the parent keeps them in sync.
        $parent = $this->project_analyzer->getCodebase();

        [$worker_channel_1, $parent_channel_1] = $this->taintChannelPair();
        [$worker_channel_2, $parent_channel_2] = $this->taintChannelPair();

        $worker_1 = $this->freshCodebase();
        $worker_1->setTaintRegistrationChannel($worker_channel_1);
        $worker_2 = $this->freshCodebase();
        $worker_2->setTaintRegistrationChannel($worker_channel_2);

        $pump_1 = $this->pumpTaintRequests($parent_channel_1, $parent);
        $pump_2 = $this->pumpTaintRequests($parent_channel_2, $parent);

        // Deliberately opposite discovery order in the two workers.
        $worker_1_bar = $worker_1->getOrRegisterTaint('bar');
        $worker_2_foo = $worker_2->getOrRegisterTaint('foo');
        $worker_1_foo = $worker_1->getOrRegisterTaint('foo');
        $worker_2_bar = $worker_2->getOrRegisterTaint('bar');

        // Every worker resolves a given name to the same bit...
        $this->assertSame($worker_1_foo, $worker_2_foo);
        $this->assertSame($worker_1_bar, $worker_2_bar);
        // ...and distinct names never share a bit.
        $this->assertNotSame($worker_1_foo, $worker_1_bar);

        $worker_channel_1->close();
        $worker_channel_2->close();
        $pump_1->await();
        $pump_2->await();
    }

    public function testRegistryRefreshPreservesAliasesAndRejectsConflicts(): void
    {
        $directory = $this->newRegistryDirectory();
        try {
            $path = $directory . DIRECTORY_SEPARATOR . 'custom_taints';
            $registry = new CustomTaintRegistry($path);
            $registry->initialize(static fn(): bool => false);

            $codebase = $this->freshCodebase();
            self::assertTrue($codebase->bindCustomTaintRegistry($registry));
            $codebase->config->custom_taints = ['project_kind' => ['input']];
            $codebase->registerConfigTaints();
            $project_kind = $codebase->getOrRegisterTaint('project_kind');
            $alias = $codebase->registerTaintAlias('plugin_alias', TaintKind::INPUT_HTML | $project_kind);

            $external = new CustomTaintRegistry($path);
            self::assertSame(['project_kind' => $project_kind], $external->initialize(static fn(): bool => true));
            $late_kind = $external->reserve('late_kind')['bit'];
            self::assertNotNull($late_kind);

            $codebase->refreshCustomTaints();
            self::assertSame('late_kind', $codebase->custom_taints[$late_kind]);
            self::assertSame(TaintKind::ALL_INPUT | $project_kind, $codebase->getInputTaints());
            self::assertSame($alias, $codebase->getOrRegisterTaint('plugin_alias'));

            $external->reserve('plugin_alias');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Conflicting custom taint assignment for plugin_alias');
            try {
                $codebase->refreshCustomTaints();
            } finally {
                self::assertSame($alias, $codebase->getOrRegisterTaint('plugin_alias'));
            }
        } finally {
            Config::removeCacheDirectory($directory);
        }
    }

    /**
     * psalm.xml, the preloaded stubs and the plugins register taints before the generation is known: binding keeps
     * their bits when the registry agrees, and else leaves the registry as it is, for the caches to stay in memory
     */
    public function testTaintsRegisteredBeforeBindingKeepTheirBitsOrBindNothing(): void
    {
        $directory = $this->newRegistryDirectory();
        try {
            $path = $directory . DIRECTORY_SEPARATOR . 'custom_taints';
            $external = new CustomTaintRegistry($path);
            $external->initialize(static fn(): bool => false);
            $external->reserve('first');

            $matching = $this->freshCodebase();
            $first = $matching->getOrRegisterTaint('first');
            $second = $matching->getOrRegisterTaint('second');
            $registry = new CustomTaintRegistry($path);
            $registry->initialize(static fn(): bool => true);
            self::assertTrue($matching->bindCustomTaintRegistry($registry));
            self::assertSame(['first' => $first, 'second' => $second], $external->snapshot());

            $conflicting = $this->freshCodebase();
            $local_second = $conflicting->getOrRegisterTaint('second');
            $conflicting->registerTaintAlias('first_alias', $local_second);
            $before = file_get_contents($path);
            $registry = new CustomTaintRegistry($path);
            $registry->initialize(static fn(): bool => true);
            self::assertFalse($conflicting->bindCustomTaintRegistry($registry));
            self::assertSame($before, file_get_contents($path));
            self::assertSame(1 << TaintKind::BUILTIN_TAINT_COUNT, $conflicting->getOrRegisterTaint('second'));
            self::assertSame(1 << (TaintKind::BUILTIN_TAINT_COUNT + 1), $conflicting->getOrRegisterTaint('third'));
            self::assertSame(['first' => $first, 'second' => $second], $external->snapshot());
        } finally {
            Config::removeCacheDirectory($directory);
        }
    }

    public function testRegistryFailureReachesWorkerInsteadOfBecomingADocblockIssue(): void
    {
        $directory = $this->newRegistryDirectory();
        try {
            $path = $directory . DIRECTORY_SEPARATOR . 'custom_taints';
            $registry = new CustomTaintRegistry($path);
            $registry->initialize(static fn(): bool => false);
            $parent = $this->project_analyzer->getCodebase();
            self::assertTrue($parent->bindCustomTaintRegistry($registry));
            file_put_contents($path, 'broken registry');

            [$worker_channel, $parent_channel] = $this->taintChannelPair();
            $worker = $this->freshCodebase();
            $worker->setTaintRegistrationChannel($worker_channel);
            $pump = $this->pumpTaintRequests($parent_channel, $parent);

            $issues = [];
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Corrupt custom taint registry');
            try {
                FunctionLikeDocblockParser::registerTaint(
                    $worker,
                    'new_taint',
                    new Raw('<?php', 'test.php', 'test.php', 0, 1),
                    $issues,
                );
            } finally {
                $worker_channel->close();
                $pump->await();
                self::assertSame([], $issues);
            }
        } finally {
            Config::removeCacheDirectory($directory);
        }
    }

    /**
     * A warm run reads the storages of the custom taints from the cache, without their docblocks: the registry of the
     * generation names their bits as the run before did, and a taint registered after them gets another bit
     */
    public function testCustomTaintBitsSurviveCacheReuseAcrossRuns(): void
    {
        $directory = $this->newRegistryDirectory();
        $path = (string) getcwd() . DIRECTORY_SEPARATOR . 'taints.php';
        $this->file_provider->registerFile($path, '<?php
            /** @psalm-taint-sink graphql $s */
            function graphqlSink(string $s): void {}

            /** @psalm-taint-source graphql-json */
            function graphqlJsonSource(): string { return ""; }');
        try {
            [$first] = $this->scanWithPersistentCache($directory, $path);
            $graphql = $first->file_storage_provider->get($path)->functions['graphqlsink']->params[0]->sinks;
            $source = $first->file_storage_provider->get($path)->functions['graphqljsonsource'];
            $graphql_json = $source->taint_source_types;
            self::assertSame('graphql', $first->custom_taints[$graphql]);
            self::assertSame('graphql-json', $first->custom_taints[$graphql_json]);

            // a new process
            RuntimeCaches::clearAll();
            [$second, $parser] = $this->scanWithPersistentCache($directory, $path);
            self::assertSame([], $parser->loads, 'the storages come from the cache');
            $storage = $second->file_storage_provider->get($path);
            self::assertSame($graphql, $storage->functions['graphqlsink']->params[0]->sinks);
            self::assertSame('graphql', $second->custom_taints[$graphql]);
            self::assertSame('graphql-json', $second->custom_taints[$graphql_json]);
            self::assertSame($graphql_json, $second->getOrRegisterTaint('graphql-json'));
            self::assertSame(1 << (TaintKind::BUILTIN_TAINT_COUNT + 2), $second->getOrRegisterTaint('brand-new'));

            // without the cache, a taint registered first gets the first bit, whatever its name
            RuntimeCaches::clearAll();
            $without_cache = (new ProjectAnalyzer(
                $this->testConfig,
                new Providers($this->file_provider, new FakeParserCacheProvider()),
            ))->getCodebase();
            self::assertSame($graphql, $without_cache->getOrRegisterTaint('graphql-json'));
        } finally {
            RuntimeCaches::clearAll();
            (new Filesystem())->remove($directory);
        }
    }

    /**
     * The codebases on the same providers share the registry of their generation: each persists the bit the registry
     * gives a taint. A codebase whose own custom taints can't be those of the registry scans without the cached
     * storages, and adds nothing to the registry.
     */
    public function testCodebasesOnTheSameProvidersShareTheRegistryOfTheirGeneration(): void
    {
        $directory = $this->newRegistryDirectory();
        $x_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'sink_x.php';
        $x_contents = '<?php
            /** @psalm-taint-sink x $s */
            function sinkX(string $s): void {}';
        $z_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'sink_z.php';
        $z_contents = '<?php
            /** @psalm-taint-sink z $s */
            function sinkZ(string $s): void {}';
        $this->file_provider->registerFile($x_path, $x_contents);
        $this->file_provider->registerFile($z_path, $z_contents);
        try {
            $config = $this->makeConfig();
            $config->cache_directory = $directory;
            $providers = $this->persistentProviders($config);
            $first = (new ProjectAnalyzer($config, $providers))->getCodebase();
            $second = (new ProjectAnalyzer($config, $providers))->getCodebase();

            // another run registered y first
            $root = AnalysisGeneration::root($config, '', CacheMode::Persistent);
            $digest = PluginActivation::none()->digest;
            self::assertNotNull($root);
            self::assertNotNull($digest);
            $generation = AnalysisGeneration::path($root, $digest, $first->analysis_php_version_id);
            $other_run = AnalysisGeneration::enter($generation, false);
            self::assertNotNull($other_run);
            $y = $other_run->registry->reserve('y')['bit'];
            unset($other_run);

            $first->addFilesToAnalyze([$x_path => $x_path]);
            $first->scanFiles();
            $x = $first->getOrRegisterTaint('x');
            self::assertNotSame($y, $x);
            $cached = new FileStorageCacheProvider($config, '');
            $cached->setScope($first->analysis_php_version_id, PluginActivation::none());
            $storage = $cached->getLatestFromCache($x_path, $x_contents);
            self::assertSame($x, $storage?->functions['sinkx']->params[0]->sinks);

            $second->prepareCacheGeneration();
            self::assertTrue($second->usesStorageCache());
            self::assertSame($x, $second->getOrRegisterTaint('x'));
            self::assertSame('y', $second->custom_taints[$y]);

            // its first custom taint has the bit of y
            $third = (new ProjectAnalyzer($config, $providers))->getCodebase();
            self::assertSame($y, $third->getOrRegisterTaint('z'));
            $third->addFilesToAnalyze([$z_path => $z_path]);
            $third->scanFiles();
            self::assertFalse($third->usesStorageCache());
            self::assertNull($cached->getLatestFromCache($z_path, $z_contents));
            $registry = new CustomTaintRegistry($generation . AnalysisGeneration::REGISTRY, true);
            self::assertSame(['y' => $y, 'x' => $x], $registry->initialize(static fn(): bool => true));
        } finally {
            RuntimeCaches::clearAll();
            (new Filesystem())->remove($directory);
        }
    }

    /**
     * Scans the file, as a new run on the persistent caches in the directory
     *
     * @return array{Codebase, CountingParserCacheProvider}
     */
    private function scanWithPersistentCache(string $directory, string $path): array
    {
        $config = $this->makeConfig();
        $config->cache_directory = $directory;
        $parser = new CountingParserCacheProvider($config, '', CacheMode::Memory);
        $codebase = (new ProjectAnalyzer($config, $this->persistentProviders($config, $parser)))->getCodebase();
        $codebase->addFilesToAnalyze([$path => $path]);
        $codebase->scanFiles();

        return [$codebase, $parser];
    }

    private function persistentProviders(Config $config, ?CountingParserCacheProvider $parser = null): Providers
    {
        return new Providers(
            $this->file_provider,
            $parser ?? new CountingParserCacheProvider($config, '', CacheMode::Memory),
            new FileStorageCacheProvider($config, ''),
            new ClassLikeStorageCacheProvider($config, ''),
            new FileReferenceCacheProvider($config, ''),
            new ProjectCacheProvider(),
        );
    }

    private function newRegistryDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-taint-binding-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        return $directory;
    }

    /**
     * A connected pair of channels typed like the ones psalm uses: the worker end receives responses and
     * sends taint names, the parent end receives names and sends responses.
     *
     * @return array{
     *     Channel<TaintRegistrationResult, string>,
     *     Channel<string, TaintRegistrationResult>
     * }
     */
    private function taintChannelPair(): array
    {
        /**
         * @var array{
         *     Channel<TaintRegistrationResult, string>,
         *     Channel<string, TaintRegistrationResult>
         * }
         */
        return createChannelPair();
    }

    /**
     * Answer taint-registration requests on $channel through $registry's single registry, like Pool does.
     *
     * @param Channel<string, TaintRegistrationResult> $channel
     */
    private function pumpTaintRequests(Channel $channel, Codebase $registry): Future
    {
        return async(static function () use ($channel, $registry): void {
            try {
                while (true) {
                    $channel->send($registry->registerTaintFromWorker($channel->receive()));
                }
            } catch (ChannelException) {
                // Channel closed once the "worker" is done.
            }
        });
    }

    private function freshCodebase(): Codebase
    {
        return (new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        ))->getCodebase();
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\PluginActivation;
use Psalm\Internal\Provider\AnalysisGeneration;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Symfony\Component\Filesystem\Filesystem;

use function clearstatcache;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fopen;
use function microtime;
use function mkdir;
use function scandir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const PHP_OS_FAMILY;
use const PHP_VERSION_ID;

final class ProjectCacheProviderTest extends TestCase
{
    /** One directory for the class, a cache directory under it for each test */
    private static string $cache_root;

    private string $cache_directory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-project-cache-test-'
            . uniqid('', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
        mkdir($this->cache_directory, 0o777, true);
    }

    public function testAReadOnlyCacheRecordsNoSuccessfulRun(): void
    {
        $provider = $this->readOnlyProvider();
        $provider->processSuccessfulRun(microtime(true), 'dev');

        self::assertSame(['.', '..'], scandir($this->cache_directory));
        self::assertFalse($provider->canDiffFiles());
    }

    public function testGoodRunAtomicallyReplacesMarkerWithRunStartTime(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Requires replacing a file while a reader has its old descriptor open');
        }

        $path = $this->cache_directory . DIRECTORY_SEPARATOR . 'good_run';
        ProjectCacheProvider::publishGoodRun($path, 1_700_000_001.75, 'first version');
        $old = fopen($path, 'rb');
        self::assertIsResource($old);
        try {
            ProjectCacheProvider::publishGoodRun($path, 1_700_000_000.25, 'second version');
            clearstatcache(true, $path);

            self::assertSame('first version', stream_get_contents($old));
            self::assertSame('second version', file_get_contents($path));
            self::assertSame(1_700_000_000, filemtime($path));
        } finally {
            fclose($old);
        }
    }

    public function testClearCacheKeepsLegacyCustomTaintsButResetsSuccessfulRun(): void
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;
        $legacy = $this->cache_directory . DIRECTORY_SEPARATOR . 'custom_taints';
        file_put_contents($legacy, 'legacy mapping');
        $root = AnalysisGeneration::root($config, '', CacheMode::Persistent);
        $digest = PluginActivation::none()->digest;
        self::assertNotNull($root);
        self::assertNotNull($digest);
        $generation = AnalysisGeneration::enter(AnalysisGeneration::path($root, $digest, PHP_VERSION_ID), false);
        self::assertNotNull($generation);
        $provider = new ProjectCacheProvider();
        $provider->setPluginActivation(PluginActivation::none());
        $provider->setGeneration($generation);
        $provider->processSuccessfulRun(microtime(true), 'dev');
        (new Cache($config, 'test'))->saveItem('key', 'value');
        self::assertTrue($provider->canDiffFiles());
        // the run is over: it releases the lock of the generation
        $directory = $generation->directory;
        $provider->setGeneration(null);
        unset($generation);

        Config::removeCacheDirectory($this->cache_directory);

        self::assertSame('legacy mapping', file_get_contents($legacy));
        self::assertFileDoesNotExist($directory . 'good_run');
        self::assertFileDoesNotExist($directory . AnalysisGeneration::REGISTRY);
        self::assertFileExists($directory . 'lock');
        self::assertNull((new Cache($config, 'test'))->getItem('key'));
    }

    /**
     * A provider kept after the run released its generation writes no marker into the cleared generation, which the
     * next run opens again
     */
    public function testProviderThatOutlivedItsGenerationWritesNoMarkerAfterAClear(): void
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;
        $root = AnalysisGeneration::root($config, '', CacheMode::Persistent);
        $digest = PluginActivation::none()->digest;
        self::assertNotNull($root);
        self::assertNotNull($digest);
        $path = AnalysisGeneration::path($root, $digest, PHP_VERSION_ID);
        $generation = AnalysisGeneration::enter($path, false);
        self::assertNotNull($generation);
        $provider = new ProjectCacheProvider();
        $provider->setPluginActivation(PluginActivation::none());
        $provider->setGeneration($generation);
        $provider->processSuccessfulRun(microtime(true), 'dev');
        self::assertTrue($provider->canDiffFiles());
        unset($generation);

        Config::removeCacheDirectory($this->cache_directory);
        $provider->processSuccessfulRun(microtime(true), 'dev');

        self::assertFalse($provider->canDiffFiles());
        self::assertFileDoesNotExist($path . 'good_run');
        // a surviving marker would make the registry refuse to start over
        self::assertNotNull(AnalysisGeneration::enter($path, false));
        self::assertFileExists($path . AnalysisGeneration::REGISTRY);
    }

    private function readOnlyProvider(): ProjectCacheProvider
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;

        return new ProjectCacheProvider(CacheMode::ReadOnly);
    }
}

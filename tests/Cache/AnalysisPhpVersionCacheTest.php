<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Closure;
use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\PluginActivation;
use Psalm\Internal\Provider\AddRemoveTaints\HtmlFunctionTainter;
use Psalm\Internal\Provider\AddRemoveTaints\JsonFunctionTainter;
use Psalm\Internal\Provider\AnalysisGeneration;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\Config\Plugin\ReportabilityExpandingHook;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Type\TaintKind;
use Symfony\Component\Filesystem\Filesystem;

use function array_diff;
use function array_diff_assoc;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function clearstatcache;
use function dirname;
use function file_put_contents;
use function fileinode;
use function gc_collect_cycles;
use function glob;
use function hash;
use function hash_file;
use function is_dir;
use function ksort;
use function microtime;
use function mkdir;
use function realpath;
use function scandir;
use function sort;
use function str_starts_with;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * What the caches hold for a file depends on the PHP version the code is analysed for, so a run for another version
 * must not use it.
 */
final class AnalysisPhpVersionCacheTest extends TestCase
{
    private const FILES = [
        'T.php' => "<?php\ntrait T { public const int C = 1; }\n",
        'M.php' => "<?php\nfunction m(int \$i): int { return match (\$i) { default => 2 }; }\n",
    ];

    private const ISSUES_FOR_7_4 = [
        'ConstantDeclarationInTrait T.php:2:11',
        'ParseError M.php:2:47',
    ];

    private const DIFF_FILES = [
        'S.php' => "<?php\nfunction s(string \$s): bool { return str_contains(\$s, 'a'); }\n",
    ];

    /** One directory for the class, a cache directory under it for each test */
    private static string $cache_root;

    private string $cache_directory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-version-cache-', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        // Release the analyzer's file handles before deleting the test cache.
        RuntimeCaches::clearAll();
        new ProjectAnalyzer(new TestConfig(), new Providers(new FakeFileProvider()));
        gc_collect_cycles();
        (new Filesystem())->remove(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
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

    /** Each run is a new process: new providers on the cache directory the runs before wrote */
    public function testCachedRunReportsTheIssuesOfItsPhpVersion(): void
    {
        $config = $this->newConfig();

        self::assertSame([], $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '8.2'));
        self::assertSame(
            self::ISSUES_FOR_7_4,
            $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '7.4'),
        );
        self::assertSame([], $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '8.2'));
    }

    /** A run that sets no version analyses for the PHP version of the process, and doesn't use what another stored */
    public function testRunWithoutAVersionDoesNotUseTheCacheOfAnotherVersion(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Memory);

        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));
        self::assertSame([], $this->analyze($config, $providers, null));
        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));
    }

    /**
     * The caches were opened for 8.2 when a new analyzer on the same providers is set to 7.4: the providers keep the
     * generation of 8.2 on disk, and the run at 7.4 keeps its entries in memory. It reports the issues of 7.4, and no
     * directory holds what was parsed for another PHP version than its own.
     */
    public function testVersionSetAfterTheCachesWereOpenedForAnotherOne(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent);

        self::assertSame([], $this->analyze($config, $providers, '8.2'));
        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));

        foreach (['php-parser', 'file_cache', 'classlike_cache', 'file_reference'] as $subdir) {
            self::assertSame([8_02_00], array_keys(self::versionDirectories($config, $subdir)), $subdir);
        }

        $m_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'M.php';
        $other_process = new ParserCacheProvider($config, '');
        $other_process->setScope(7_04_00, PluginActivation::none());
        self::assertNull($other_process->loadStatementsFromCache($m_path, self::FILES['M.php']));
        $other_process->setScope(8_02_00, PluginActivation::none());
        $statements = $other_process->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertSame([], $statements[1]);
    }

    /**
     * After a run at 8.2, a new analyzer on the same providers runs at 7.4 in memory: a new process at 7.4 finds no
     * entry of it, and reports the issues a run without a cache does
     */
    public function testNewProcessAtTheVersionOfALaterAnalyzerReportsWhatANoCacheRunDoes(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent);
        self::assertSame([], $this->analyze($config, $providers, '8.2'));
        self::assertSame(self::ISSUES_FOR_7_4, $this->analyze($config, $providers, '7.4'));

        $without_cache = $this->analyze($config, $this->newProviders($config, CacheMode::Memory), '7.4');
        self::assertSame(self::ISSUES_FOR_7_4, $without_cache);
        self::assertSame(
            $without_cache,
            $this->analyze($config, $this->newProviders($config, CacheMode::Persistent), '7.4'),
        );
    }

    /**
     * The parser outlives the analyzer: a new analyzer that analyses for another PHP version must not parse with the
     * parser of the one before, and store what it parsed as the statements of its own version. The providers keep the
     * generation of 7.4 on disk, so the statements of the PHP version of the process stay in memory.
     */
    public function testNewAnalyzerDoesNotParseForThePhpVersionOfTheOneBefore(): void
    {
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent);
        $m_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'M.php';

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        $project_analyzer->setPhpVersion('7.4', 'tests');
        $project_analyzer->getCodebase()->getStatementsForFile($m_path);
        // without RuntimeCaches::clearAll(), which drops the parser
        (new ProjectAnalyzer($config, $providers))->getCodebase()->getStatementsForFile($m_path);

        $statements = $providers->parser_cache_provider?->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertSame([], $statements[1], 'the statements of the PHP version of the process have no parse error');

        $other_process = new ParserCacheProvider($config, '');
        self::assertNull($other_process->loadStatementsFromCache($m_path, self::FILES['M.php']));
        $other_process->setScope(7_04_00, PluginActivation::none());
        $statements = $other_process->loadStatementsFromCache($m_path, self::FILES['M.php']);
        self::assertNotNull($statements);
        self::assertCount(1, $statements[1], 'the parse error of 7.4');
    }

    /**
     * `check($dir, true)` reports the issues of the files that didn't change from the reference cache, which must be
     * the one of the run's version
     */
    public function testDiffRunReportsTheIssuesOfItsPhpVersion(): void
    {
        $config = $this->newConfig();
        $undefined_function = ['UndefinedFunction S.php:2:38'];

        self::assertSame([], $this->analyzeDiff($config, '8.2'));

        // nothing is cached for 7.4 yet, so every file is analysed
        self::assertSame($undefined_function, $this->analyzeDiff($config, '7.4'));
        self::assertFalse(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        self::assertSame($undefined_function, $this->analyzeDiff($config, '7.4'));
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        self::assertSame([], $this->analyzeDiff($config, '8.2'));
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);
    }

    /**
     * A run with a plugin must not move the file contents a diff without it compares against, nor the references
     * that diff reports the unchanged files from
     */
    public function testDiffUsesTheFileContentsOfItsPluginActivation(): void
    {
        $before = ['S.php' => '<?php function s(): int { return 1; }'];
        $after = ['S.php' => '<?php function s(): int { return "changed"; }'];

        $config = $this->newConfig();
        for ($run = 0; $run < 2; ++$run) {
            $providers = $this->newProviders($config, CacheMode::Persistent, $before);
            self::assertSame([], $this->analyze($config, $providers, '8.2', true));
        }
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        $plugin_config = $this->newConfig();
        $plugin_config->addPluginClass(CacheVariantScanPlugin::class);
        $providers = $this->newProviders($plugin_config, CacheMode::Persistent, $after);
        $with_plugin = $this->analyze($plugin_config, $providers, '8.2', true);
        self::assertNotEmpty($with_plugin);

        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Persistent, $after);
        $without_plugin = $this->analyze($config, $providers, '8.2', true);
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);
        self::assertSame($with_plugin, $without_plugin);
    }

    /** The preloaded stubs are scanned before the diff compares the project files, which can be one of them */
    public function testDiffSeesTheChangeOfAPreloadedStubOfTheProject(): void
    {
        $before = ['S.php' => '<?php function s(): int { return 1; }'];
        $after = ['S.php' => '<?php function s(): int { return "changed"; }'];
        $base_dir = $this->cache_directory . DIRECTORY_SEPARATOR . 'project';
        $s_path = $base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'S.php';
        self::assertTrue(mkdir(dirname($s_path), 0777, true));
        self::assertNotFalse(file_put_contents($s_path, $before['S.php']));
        $base_dir = realpath($base_dir);
        self::assertNotFalse($base_dir);
        $stub = '<stubs><file name="src/S.php" preloadClasses="true"/></stubs>';

        $config = $this->newConfig($base_dir, $stub);
        for ($run = 0; $run < 2; ++$run) {
            $providers = $this->newProviders($config, CacheMode::Persistent, $before);
            self::assertSame([], $this->analyze($config, $providers, '8.2', true));
        }
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);

        $cold_config = $this->newConfig($base_dir, $stub);
        $cold = $this->analyze($cold_config, $this->newProviders($cold_config, CacheMode::Memory, $after), '8.2');
        self::assertNotEmpty($cold);

        $config = $this->newConfig($base_dir, $stub);
        $providers = $this->newProviders($config, CacheMode::Persistent, $after);
        self::assertSame($cold, $this->analyze($config, $providers, '8.2', true));
    }

    /**
     * A run whose custom taints can't be those of the registry of the generation keeps every result in memory: it
     * writes no reference and no marker, and the next diff run reports what a run without a cache reports
     */
    public function testRunRefusedByTheRegistryKeepsItsResultsInMemory(): void
    {
        $files = ['K.php' => '<?php
            /** @psalm-taint-source kind */
            function source(): string { return ""; }

            /** @psalm-taint-sink kind $s */
            function sink(string $s): void {}

            sink(source());'];
        $config = $this->newConfig();
        $track = static function (ProjectAnalyzer $project_analyzer): void {
            $project_analyzer->trackTaintedInputs();
        };
        $providers = $this->newProviders($config, CacheMode::Memory, $files);
        $without_cache = $this->analyze($config, $providers, '8.2', true, $track);
        self::assertCount(1, $without_cache);
        self::assertStringStartsWith('TaintedCustom K.php:', $without_cache[0]);

        $providers = $this->newProviders($config, CacheMode::Persistent, $files);
        self::assertSame($without_cache, $this->analyze($config, $providers, '8.2', true, $track));
        $references = self::filesIn(self::versionDirectories($config, 'file_reference')[8_02_00]);
        $root = AnalysisGeneration::root($config, '', CacheMode::Persistent);
        $digest = PluginActivation::none()->digest;
        self::assertNotNull($root);
        self::assertNotNull($digest);
        $good_run = AnalysisGeneration::path($root, $digest, 8_02_00) . 'good_run';
        $marker = fileinode($good_run);

        // kind is a built-in taint for this run, and a custom one in the registry
        $providers = $this->newProviders($config, CacheMode::Persistent, $files);
        $refused = $this->analyze(
            $config,
            $providers,
            '8.2',
            true,
            static function (ProjectAnalyzer $project_analyzer): void {
                $project_analyzer->trackTaintedInputs();
                $project_analyzer->getCodebase()->registerTaintAlias('kind', TaintKind::INPUT_HTML);
            },
        );
        self::assertNotSame($without_cache, $refused);
        self::assertSame($references, self::filesIn(self::versionDirectories($config, 'file_reference')[8_02_00]));
        clearstatcache(true, $good_run);
        self::assertSame($marker, fileinode($good_run));

        $providers = $this->newProviders($config, CacheMode::Persistent, $files);
        self::assertSame($without_cache, $this->analyze($config, $providers, '8.2', true, $track));
        self::assertTrue(ProjectAnalyzer::getInstance()->getCodebase()->diff_run);
    }

    /** The statements of the preloaded stubs stay on disk for the next run, apart from those of the analysis */
    public function testNextRunReadsThePreloadedStubsFromTheCache(): void
    {
        $files = ['S.php' => '<?php function s(): int { return 1; }'];
        $base_dir = $this->cache_directory . DIRECTORY_SEPARATOR . 'project';
        $s_path = $base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'S.php';
        self::assertTrue(mkdir(dirname($s_path), 0777, true));
        self::assertNotFalse(file_put_contents($s_path, $files['S.php']));
        $base_dir = realpath($base_dir);
        self::assertNotFalse($base_dir);

        $config = $this->newConfig($base_dir, '<stubs><file name="src/S.php" preloadClasses="true"/></stubs>');
        $providers = $this->newProviders($config, CacheMode::Persistent, $files);
        self::assertSame([], $this->analyze($config, $providers, '8.2'));

        $preload_cache = new ParserCacheProvider($config, '');
        $preload_cache->setScope(8_02_00, PluginActivation::preload(PluginActivation::none()));
        self::assertNotNull($preload_cache->loadStatementsFromCache(
            $base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'S.php',
            $files['S.php'],
        ));
    }

    /**
     * Registering the plugins, Psalm's own hooks among them, keeps the contents in memory that a diff on reused
     * providers compares against. Providers that have none treat every file as changed.
     */
    public function testDiffComparesAgainstTheContentsInMemoryOfReusedProviders(): void
    {
        $files = [
            'S.php' => '<?php function s(): int { return 1; }',
            'U.php' => '<?php function u(): int { return 1; }',
        ];
        $changed_files = ['S.php' => '<?php function s(): int { return "changed"; }'] + $files;
        $config = $this->newConfig();
        $src = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $providers = $this->newProviders($config, CacheMode::Persistent, $files, CacheMode::Memory);
        self::assertSame([], $this->analyze($config, $providers, '8.2', true));
        $file_provider = $providers->file_provider;
        self::assertInstanceOf(FakeFileProvider::class, $file_provider);
        $file_provider->registerFile($src . 'S.php', $changed_files['S.php']);
        $changed = $this->analyze($config, $providers, '8.2', true);
        self::assertNotEmpty($changed);
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        self::assertTrue($codebase->diff_run);
        self::assertArrayNotHasKey($src . 'U.php', $codebase->scanner->getScannedFiles());

        $providers = $this->newProviders($config, CacheMode::Persistent, $changed_files, CacheMode::Memory);
        self::assertSame($changed, $this->analyze($config, $providers, '8.2', true));
    }

    /** A caller's hooks stay when the plugins are initialized again, and the hooks of the plugins are not doubled */
    public function testInitializingThePluginsAgainKeepsTheHooksOfCallers(): void
    {
        $config = $this->newConfig();
        $config->addPluginClass(CacheVariantScanPlugin::class);
        $project_analyzer = new ProjectAnalyzer($config, $this->newProviders($config, CacheMode::Memory));
        $config->eventDispatcher->after_codebase_populated[] = ReportabilityExpandingHook::class;

        $config->initializePlugins($project_analyzer);
        $config->initializePlugins($project_analyzer);

        self::assertSame([ReportabilityExpandingHook::class], $config->eventDispatcher->after_codebase_populated);
        self::assertSame(
            [CacheVariantScanPlugin::class, HtmlFunctionTainter::class, JsonFunctionTainter::class],
            $config->eventDispatcher->getHookClasses()[0],
        );
    }

    /**
     * Providers built for one config serve the analyzer of another: the caches hold the results of the plugins of
     * the analyzer's config, also when the caller initializes them and scans without check()
     */
    public function testReusedProvidersHoldTheResultsOfThePluginsOfANewConfig(): void
    {
        $contract = ['Contract.php' => '<?php interface CacheVariantContract { public function value(): string; }'];
        $config = $this->newConfig();
        $providers = $this->newProviders($config, CacheMode::Memory, $contract);
        $path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Contract.php';
        $plugin_config = $this->newConfig();
        $plugin_config->addPluginClass(CacheVariantScanPlugin::class);

        foreach (['string' => $config, 'int' => $plugin_config] as $return_type => $analyzer_config) {
            RuntimeCaches::clearAll();
            $project_analyzer = new ProjectAnalyzer($analyzer_config, $providers);
            $analyzer_config->initializePlugins($project_analyzer);
            $codebase = $project_analyzer->getCodebase();
            $codebase->scanner->addFilesToDeepScan([$path => $path]);
            $codebase->scanFiles();

            $storage = $codebase->classlike_storage_provider->get('CacheVariantContract');
            self::assertSame($return_type, $storage->methods['value']->return_type?->getId());
        }
    }

    /**
     * Psalm did not see the bytes PHPUnit's autoloader loaded the plugin from: its results stay in memory, also
     * without the array cache, and none is written to the cache directory
     */
    public function testResultsOfAPluginOfUnknownCodeStayInMemory(): void
    {
        $contract = ['Contract.php' => '<?php interface CacheVariantContract { public function value(): string; }'];
        $config = $this->newConfig();
        $config->array_cache = false;
        $config->addPluginClass(CacheVariantScanPlugin::class);
        $providers = $this->newProviders($config, CacheMode::Persistent, $contract);
        $path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Contract.php';

        $this->analyze($config, $providers, null);

        self::assertNull($providers->getPluginActivation()->digest);
        $parser = $providers->parser_cache_provider;
        self::assertNotNull($parser?->loadStatementsFromCache($path, $contract['Contract.php']));
        self::assertSame([], glob(
            $config->getCacheDirectory() . DIRECTORY_SEPARATOR . 'analysis' . DIRECTORY_SEPARATOR . '*'
                . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'php-parser'
                . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . hash('xxh128', $path),
        ));
    }

    public function testEachPhpVersionHasItsOwnEntries(): void
    {
        $config = $this->newConfig();
        $config->array_cache = false;

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        self::assertNull($cache->getItem('key', 'hash'));
        self::assertFalse($cache->hasItem('key'));
        $cache->saveItem('key', '7.4', 'hash');

        $other_process = new Cache($config, 'test');
        $other_process->setAnalysisPhpVersion(8_02_00);
        self::assertSame('8.2', $other_process->getItem('key', 'hash'));
        $other_process->setAnalysisPhpVersion(7_04_00);
        self::assertSame('7.4', $other_process->getItem('key', 'hash'));
    }

    public function testConsolidationConsolidatesEveryPhpVersion(): void
    {
        // glob() would read the brackets as a pattern
        $this->cache_directory .= DIRECTORY_SEPARATOR . 'cache[x]';
        $config = $this->newConfig();

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('key', '7.4', 'hash');
        // Release the writer's lock so consolidation does not skip that generation.
        unset($cache);

        (new Cache($config, 'test'))->consolidate();

        $version_directories = self::versionDirectories($config, 'test');
        self::assertSame([7_04_00, 8_02_00], array_keys($version_directories));
        foreach ($version_directories as $version => $directory) {
            $names = self::namesIn($directory);
            self::assertContains('consolidated', $names, "$version is consolidated");
            self::assertNotContains(hash('xxh128', 'key'), $names, "$version has no loose entry");
        }

        $reader = new Cache($config, 'test');
        $reader->setAnalysisPhpVersion(7_04_00);
        self::assertSame('7.4', $reader->getItem('key', 'hash'));
    }

    public function testConsolidationLeavesAPhpVersionWithoutNewEntriesAsItIs(): void
    {
        $config = $this->newConfig();

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(8_02_00);
        $cache->saveItem('key', '8.2', 'hash');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('key', '7.4', 'hash');
        unset($cache);
        (new Cache($config, 'test'))->consolidate();
        $data_files = array_map(self::dataFileIn(...), self::versionDirectories($config, 'test'));

        $cache = new Cache($config, 'test');
        $cache->setAnalysisPhpVersion(7_04_00);
        $cache->saveItem('other key', '7.4', 'hash');
        unset($cache);
        (new Cache($config, 'test'))->consolidate();
        $consolidated_again = array_map(self::dataFileIn(...), self::versionDirectories($config, 'test'));

        self::assertSame([7_04_00, 8_02_00], array_keys($consolidated_again));
        self::assertSame([7_04_00], array_keys(array_diff_assoc($consolidated_again, $data_files)));
    }

    /**
     * The directory of the entries of each analysed PHP version of the cache, in any plugin activation, read without
     * glob(), which would read wildcards in the path of the cache directory
     *
     * @return array<int, string>
     */
    private static function versionDirectories(Config $config, string $subdir): array
    {
        $identities = $config->getCacheDirectory() . DIRECTORY_SEPARATOR . 'analysis';
        $directories = [];
        foreach (self::namesIn($identities) as $identity) {
            $activations = $identities . DIRECTORY_SEPARATOR . $identity;
            foreach (self::namesIn($activations) as $activation) {
                $versions = $activations . DIRECTORY_SEPARATOR . $activation;
                foreach (self::namesIn($versions) as $version) {
                    $entries = $versions . DIRECTORY_SEPARATOR . $version . DIRECTORY_SEPARATOR . $subdir;
                    if (is_dir($entries)) {
                        foreach (self::namesIn($entries) as $hash) {
                            $directories[(int) $version] = $entries . DIRECTORY_SEPARATOR . $hash;
                        }
                    }
                }
            }
        }
        ksort($directories);

        return $directories;
    }

    /** @return array<string, string> the xxh128 of each file of the directory but the lock, by name */
    private static function filesIn(string $directory): array
    {
        $files = [];
        foreach (self::namesIn($directory) as $name) {
            if ($name !== 'lock') {
                $files[$name] = (string) hash_file('xxh128', $directory . DIRECTORY_SEPARATOR . $name);
            }
        }
        ksort($files);

        return $files;
    }

    /** @return list<string> */
    private static function namesIn(string $directory): array
    {
        $names = scandir($directory);
        self::assertNotFalse($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private static function dataFileIn(string $directory): string
    {
        $data_files = array_values(array_filter(
            self::namesIn($directory),
            static fn(string $name): bool => str_starts_with($name, 'consolidated-'),
        ));
        self::assertCount(1, $data_files);

        return $data_files[0];
    }

    private function newConfig(
        string $base_dir = __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
        string $xml = '',
    ): Config {
        $config = Config::loadFromXML(
            $base_dir,
            '<?xml version="1.0"?>
                <psalm cacheDirectory="' . $this->cache_directory . '">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    ' . $xml . '
                </psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        return $config;
    }

    /** @param array<string, string> $files */
    private function newProviders(
        Config $config,
        CacheMode $mode,
        array $files = self::FILES,
        ?CacheMode $parser_mode = null,
    ): Providers {
        $file_provider = new FakeFileProvider();
        foreach ($files as $file_name => $code) {
            $file_provider->registerFile(
                $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $file_name,
                $code,
            );
        }

        return new Providers(
            $file_provider,
            new ParserCacheProvider($config, '', $parser_mode ?? $mode),
            new FileStorageCacheProvider($config, '', $mode),
            new ClassLikeStorageCacheProvider($config, '', $mode),
            new FileReferenceCacheProvider($config, '', $mode),
            new ProjectCacheProvider($mode),
        );
    }

    /**
     * A `check($dir, true)` run in a new process, on the persistent caches of the runs before
     *
     * @return list<string>
     */
    private function analyzeDiff(Config $config, string $php_version): array
    {
        return $this->analyze(
            $config,
            $this->newProviders($config, CacheMode::Persistent, self::DIFF_FILES),
            $php_version,
            true,
        );
    }

    /**
     * @param ?string $php_version null for the PHP version of the process
     * @param (Closure(ProjectAnalyzer): void)|null $setup what the caller does with the analyzer before the run
     * @return list<string> the issues as `Type file:line:column`, sorted
     */
    private function analyze(
        Config $config,
        Providers $providers,
        ?string $php_version,
        bool $is_diff = false,
        ?Closure $setup = null,
    ): array {
        RuntimeCaches::clearAll();

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        if ($php_version !== null) {
            $project_analyzer->setPhpVersion($php_version, 'tests');
        }
        if ($setup !== null) {
            $setup($project_analyzer);
        }
        $project_analyzer->check($config->base_dir, $is_diff);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ' ' . basename($issue->file_name) . ':' . $issue->line_from . ':'
                    . $issue->column_from;
            }
        }
        sort($issues);

        return $issues;
    }
}

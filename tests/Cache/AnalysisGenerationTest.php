<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\CacheMode;
use Psalm\Internal\PluginActivation;
use Psalm\Internal\Provider\AnalysisGeneration;
use Psalm\Internal\Provider\CustomTaintRegistry;
use Psalm\Type\TaintKind;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

use function array_flip;
use function array_intersect_key;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function fclose;
use function fgets;
use function file_exists;
use function file_put_contents;
use function fileinode;
use function flock;
use function fopen;
use function fwrite;
use function hash;
use function is_array;
use function is_dir;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function realpath;
use function serialize;
use function sort;
use function str_replace;
use function stream_select;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const LOCK_UN;
use const PHP_BINARY;
use const STDERR;

/**
 * Whole runs in separate processes that share one cache directory. A run waits for the test at each step, so that
 * the test chooses how the runs overlap.
 */
#[RequiresOperatingSystem('^(?!WIN)')]
final class AnalysisGenerationTest extends TestCase
{
    /**
     * A run of the files it is given, bootstrapped as the tests are. In the modes `scan` and `analyze` it binds the
     * generation, scans, and analyses if asked, and reports each step and waits for "continue" after it. In the modes
     * `check` and `diff` it runs ProjectAnalyzer::check() and finish(), as the CLI does, and reports once. The caches
     * are `persistent`, `read-only` or in `memory`.
     */
    private const RUN = <<<'PHP'
        // the test reads the reports from the output
        ini_set('display_errors', 'stderr');
        require $argv[1];
        define('PSALM_VERSION', \Psalm\Internal\VersionUtils::getPsalmVersion());
        define('PHP_PARSER_VERSION', \Psalm\Internal\VersionUtils::getPhpParserVersion());
        [, , $base_dir, $xml, $php_version, $mode, $cache_mode] = $argv;
        $files = array_slice($argv, 7);
        $cache_mode = match ($cache_mode) {
            'memory' => \Psalm\Internal\CacheMode::Memory,
            'read-only' => \Psalm\Internal\CacheMode::ReadOnly,
            default => \Psalm\Internal\CacheMode::Persistent,
        };

        $config = \Psalm\Config::loadFromXML($base_dir, $xml);
        $config->setIncludeCollector(new \Psalm\Internal\IncludeCollector());
        $parser = new \Psalm\Tests\Internal\Provider\CountingParserCacheProvider($config, '', $cache_mode);
        $providers = new \Psalm\Internal\Provider\Providers(
            new \Psalm\Internal\Provider\FileProvider(),
            $parser,
            new \Psalm\Internal\Provider\FileStorageCacheProvider($config, '', $cache_mode),
            new \Psalm\Internal\Provider\ClassLikeStorageCacheProvider($config, '', $cache_mode),
            new \Psalm\Internal\Provider\FileReferenceCacheProvider($config, '', $cache_mode),
            new \Psalm\Internal\Provider\ProjectCacheProvider($cache_mode),
        );
        $project_analyzer = new \Psalm\Internal\Analyzer\ProjectAnalyzer($config, $providers);
        // after the analyzer is built, as ProjectBootstrap does
        $project_analyzer->setPhpVersion($php_version, 'tests');
        $project_analyzer->trackTaintedInputs();
        // as ProjectBootstrap does
        $project_analyzer->getCodebase()->all_functions_global = $config->all_functions_global;
        $codebase = $project_analyzer->getCodebase();

        $issues = static function (): array {
            $issues = [];
            foreach (\Psalm\IssueBuffer::getIssuesData() as $file_issues) {
                foreach ($file_issues as $issue) {
                    $issues[] = $issue->type . ' ' . basename($issue->file_name) . ':' . $issue->line_from . ' '
                        . $issue->message;
                }
            }
            sort($issues);

            return $issues;
        };
        $report = static function (string $step, array $data, bool $wait = true) use ($codebase): void {
            fwrite(STDOUT, json_encode(['step' => $step, 'taints' => $codebase->custom_taints] + $data) . "\n");
            if ($wait && fgets(STDIN) !== "continue\n") {
                exit(3);
            }
        };

        if ($mode === 'check' || $mode === 'diff') {
            $project_analyzer->check($base_dir, $mode === 'diff');
            $project_analyzer->finish(microtime(true), PSALM_VERSION);
            $report('checked', [
                'issues' => $issues(),
                'diff_run' => $codebase->diff_run,
                'loads' => array_keys($parser->loads),
            ], false);
            exit(0);
        }

        $codebase->prepareCacheGeneration();
        $report('bound', []);
        $codebase->addFilesToAnalyze(array_combine($files, $files));
        $codebase->scanFiles();
        $report('scanned', ['loads' => array_keys($parser->loads)]);
        if ($mode === 'analyze') {
            $codebase->analyzer->analyzeFiles($project_analyzer, 1, false);
            $report('analyzed', ['issues' => $issues()]);
        }
        PHP;

    private string $directory;

    private string $project;

    private string $cache;

    /** @var list<array{resource, resource, resource}> */
    private array $runs = [];

    #[Override]
    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-generation-' . bin2hex(random_bytes(8));
        $project = $directory . DIRECTORY_SEPARATOR . 'project' . DIRECTORY_SEPARATOR;
        self::assertTrue(mkdir($project . 'src', 0o777, true));
        self::assertTrue(mkdir($project . 'lib'));
        $real = realpath($directory);
        self::assertIsString($real);
        $this->directory = $real;
        $this->project = $real . DIRECTORY_SEPARATOR . 'project';
        $this->cache = $real . DIRECTORY_SEPARATOR . 'cache';

        $this->write('lib/sink.php', <<<'PHP'
            <?php
            /** @psalm-taint-sink custom_x $s */
            function sink_x(string $s): void {}

            /** @psalm-taint-sink custom_common $s */
            function sink_common(string $s): void {}
            PHP);
        $this->write('lib/Source.php', <<<'PHP'
            <?php
            final class Source
            {
                /** @psalm-taint-source custom_y */
                public static function y(): string { return ''; }

                /** @psalm-taint-source custom_common */
                public static function common(): string { return ''; }
            }
            PHP);
        $this->write('src/call.php', <<<'PHP'
            <?php
            sink_x(Source::y());
            sink_common(Source::common());
            PHP);
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->runs as [$process, $input, $output]) {
            fclose($input);
            fclose($output);
            proc_terminate($process);
            proc_close($process);
        }
        (new Filesystem())->remove($this->directory);
    }

    /**
     * Two runs bind the same empty generation before either scans: each reserves the taints of its own storages,
     * the name both use gets one bit, and a later run reads both storages from the cache with the right names
     */
    public function testOverlappingRunsReserveTheTaintsOfTheirStoragesInOneRegistry(): void
    {
        $sink = $this->startRun('8.2', 'scan', $this->path('lib/sink.php'));
        $source = $this->startRun('8.2', 'scan', $this->path('lib/Source.php'));
        self::assertSame([], self::expect($sink, 'bound')['taints']);
        self::assertSame([], self::expect($source, 'bound')['taints']);
        self::proceed($sink);
        self::proceed($source);
        $sink_taints = array_flip(self::expect($sink, 'scanned')['taints']);
        $source_taints = array_flip(self::expect($source, 'scanned')['taints']);

        // they end in the opposite order of their start
        $this->end($source);
        $this->end($sink);

        $registry = $this->registry('8.2');
        self::assertCount(3, $registry);
        self::assertSame($registry['custom_x'], $sink_taints['custom_x']);
        self::assertSame($registry['custom_y'], $source_taints['custom_y']);
        self::assertSame($registry['custom_common'], $sink_taints['custom_common']);
        self::assertSame($registry['custom_common'], $source_taints['custom_common']);
        self::assertEquals(
            array_intersect_key($sink_taints, $source_taints),
            array_intersect_key($source_taints, $sink_taints),
        );

        $warm = $this->startRun(
            '8.2',
            'analyze',
            $this->path('lib/sink.php'),
            $this->path('lib/Source.php'),
            $this->path('src/call.php'),
        );
        self::expect($warm, 'bound');
        self::proceed($warm);
        // the storages of the two files come from the cache: the scan parses only the new file
        self::assertSame([$this->path('src/call.php')], self::expect($warm, 'scanned')['loads']);
        self::proceed($warm);
        $issues = self::expect($warm, 'analyzed')['issues'];
        $this->end($warm);

        // Psalm reports a sink of a parameter where the parameter is declared
        $expected = $this->coldIssues(
            $this->path('lib/sink.php'),
            $this->path('lib/Source.php'),
            $this->path('src/call.php'),
        );
        self::assertCount(1, $expected);
        self::assertStringEndsWith(' Detected tainted custom_common', $expected[0]);
        self::assertSame($expected, $issues);
    }

    /**
     * A run that bound an empty registry reads the storages another run wrote with a taint it never registered, and
     * names it from the registry before it reports
     */
    public function testRunNamesTheTaintsOfStoragesWrittenAfterItBound(): void
    {
        $this->write('lib/Late.php', <<<'PHP'
            <?php
            final class Late
            {
                /** @psalm-taint-source late */
                public static function get(): string { return ''; }

                /** @psalm-taint-sink late $s */
                public static function sink(string $s): void {}
            }
            PHP);
        $this->write('src/late.php', "<?php\nLate::sink(Late::get());\n");

        $reader = $this->startRun('8.2', 'analyze', $this->path('lib/Late.php'), $this->path('src/late.php'));
        self::assertSame([], self::expect($reader, 'bound')['taints']);

        $writer = $this->startRun('8.2', 'scan', $this->path('lib/Late.php'));
        self::expect($writer, 'bound');
        self::proceed($writer);
        $late = array_flip(self::expect($writer, 'scanned')['taints'])['late'];

        self::proceed($reader);
        self::assertSame([$this->path('src/late.php')], self::expect($reader, 'scanned')['loads']);
        self::proceed($reader);
        $analyzed = self::expect($reader, 'analyzed');
        $this->end($reader);
        $this->end($writer);

        $expected = $this->coldIssues($this->path('lib/Late.php'), $this->path('src/late.php'));
        self::assertCount(1, $expected);
        self::assertStringEndsWith(' Detected tainted late', $expected[0]);
        self::assertSame($expected, $analyzed['issues']);
        self::assertSame(['late' => $late], array_flip($analyzed['taints']));
    }

    /**
     * A read-only run pins the registry of its generation for as long as it runs: a writer that only uses taints the
     * registry knows binds and scans without waiting for it, and changes nothing in the registry
     */
    public function testWriterWithKnownTaintsDoesNotWaitForAPinnedReadOnlyRun(): void
    {
        $this->write('lib/known.php', <<<'PHP'
            <?php
            /** @psalm-taint-sink custom_x $s */
            function sink_known(string $s): void {}
            PHP);
        $seed = $this->startRun('8.2', 'scan', $this->path('lib/sink.php'));
        self::expect($seed, 'bound');
        self::proceed($seed);
        self::expect($seed, 'scanned');
        $this->end($seed);
        $registry = $this->registry('8.2');

        $reader = $this->startRunWith('read-only', '8.2', 'scan', $this->path('lib/sink.php'));
        self::assertEquals(array_flip($registry), self::expect($reader, 'bound')['taints']);

        $writer = $this->startRun('8.2', 'scan', $this->path('lib/known.php'));
        self::expect($writer, 'bound');
        self::proceed($writer);
        self::assertSame($registry['custom_x'], array_flip(self::expect($writer, 'scanned')['taints'])['custom_x']);
        $this->end($writer);

        self::proceed($reader);
        self::expect($reader, 'scanned');
        $this->end($reader);
        self::assertSame($registry, $this->registry('8.2'));
    }

    /**
     * A read-only run decides under the lock of the registry whether the generation is cold: while a writer holds it to
     * publish the first registry, the run waits, and then pins that registry
     */
    public function testReadOnlyRunWaitsForTheFirstRegistryOfAWriter(): void
    {
        $generation = $this->generation('8.2');
        self::assertTrue(mkdir($generation, 0o777, true));
        self::assertNotFalse(file_put_contents($generation . 'lock', ''));
        $registry = $generation . AnalysisGeneration::REGISTRY;
        $writer_lock = fopen($registry . '.lock', 'c+b');
        self::assertIsResource($writer_lock);
        self::assertTrue(flock($writer_lock, LOCK_EX));

        $reader = proc_open(
            [
                PHP_BINARY,
                '-r',
                <<<'PHP'
                    ini_set('display_errors', 'stderr');
                    require $argv[1];
                    $generation = \Psalm\Internal\Provider\AnalysisGeneration::enter($argv[2], true);
                    $report = $generation === null ? 'cold' : json_encode($generation->registry->snapshot());
                    fwrite(STDOUT, $report . "\n");
                    PHP,
                dirname(__DIR__) . '/autoload.php',
                $generation,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        self::assertIsResource($reader);
        try {
            $read = [$pipes[1]];
            $write = $except = null;
            self::assertSame(0, stream_select($read, $write, $except, 1), 'The run did not wait for the writer');

            $first = 1 << TaintKind::BUILTIN_TAINT_COUNT;
            $payload = serialize(['first' => $first]);
            self::assertNotFalse(file_put_contents($registry, hash('xxh128', $payload, true) . $payload));
            self::assertTrue(flock($writer_lock, LOCK_UN));

            $read = [$pipes[1]];
            self::assertSame(1, stream_select($read, $write, $except, 120), 'The run did not read the registry');
            self::assertSame('{"first":' . $first . "}\n", fgets($pipes[1]));
        } finally {
            fclose($writer_lock);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_terminate($reader);
            proc_close($reader);
        }
    }

    /**
     * Each analysed PHP version has its own registry and marker: the same names get other bits in another
     * generation, and a `--diff` run only compares against a full run of its own version. The first `--diff` run
     * finds no successful run and analyses every file, recording the references a later one needs.
     */
    public function testEachPhpVersionHasItsOwnRegistryAndSuccessfulRun(): void
    {
        // only these two names, in the order of this file
        unlink($this->path('lib/sink.php'));
        unlink($this->path('lib/Source.php'));
        $this->write('lib/kinds.php', <<<'PHP'
            <?php
            /** @psalm-taint-sink beta $s */
            function sink_beta(string $s): void {}

            /** @psalm-taint-source alpha */
            function source_alpha(): string { return ''; }

            /** @psalm-taint-source beta */
            function source_beta(): string { return ''; }

            /** @psalm-taint-sink alpha $s */
            function sink_alpha(string $s): void {}
            PHP);
        $this->write('src/call.php', "<?php\nsink_alpha(source_beta());\nsink_beta(source_beta());\n");
        $first = 1 << TaintKind::BUILTIN_TAINT_COUNT;
        $second = $first << 1;

        // a run for 8.2 reserved the names in the other order
        $other = $this->generation('8.2');
        self::assertTrue(mkdir($other, 0o777, true));
        $seed = new CustomTaintRegistry($other . AnalysisGeneration::REGISTRY);
        $seed->initialize(static fn(): bool => false);
        $seed->reserve('alpha');
        $seed->reserve('beta');
        unset($seed);

        $expected = $this->check('7.4', 'check', 'memory')['issues'];
        self::assertCount(1, $expected);
        self::assertStringEndsWith(' Detected tainted beta', $expected[0]);
        $cold = $this->check('7.4', 'diff');
        self::assertFalse($cold['diff_run']);
        self::assertSame($expected, $cold['issues']);
        self::assertSame(['beta' => $first, 'alpha' => $second], $this->registry('7.4'));
        self::assertSame(['alpha' => $first, 'beta' => $second], $this->registry('8.2'));
        self::assertFileExists($this->generation('7.4') . 'good_run');
        self::assertFileDoesNotExist($other . 'good_run');

        $warm = $this->check('7.4', 'diff');
        self::assertTrue($warm['diff_run']);
        self::assertSame($expected, $warm['issues']);
        self::assertNotContains($this->path('lib/kinds.php'), $warm['loads']);

        // no successful run of 8.2 to compare against, and none of the entries of 7.4 to read
        $other_version = $this->check('8.2', 'diff');
        self::assertFalse($other_version['diff_run']);
        self::assertSame($expected, $other_version['issues']);
        self::assertContains($this->path('lib/kinds.php'), $other_version['loads']);
        self::assertSame(['alpha' => $first, 'beta' => $second], $this->registry('8.2'));
    }

    /**
     * `--clear-cache` skips the generation a run uses, and clears its idle sibling: the entries, then the registry and
     * the marker, keeping the lock file the runs share
     */
    public function testClearCacheSkipsABusyGenerationAndClearsItsIdleSibling(): void
    {
        $idle = $this->generation('7.4');
        $busy = $this->generation('8.2');
        $this->check('7.4', 'check');
        self::assertFileExists($idle . 'good_run');

        $run = $this->startRun('8.2', 'scan', $this->path('lib/sink.php'));
        self::expect($run, 'bound');
        self::proceed($run);
        self::expect($run, 'scanned');
        $busy_entries = self::entriesIn($busy);
        self::assertContains(AnalysisGeneration::REGISTRY, $busy_entries);
        self::assertGreaterThan(1, count($busy_entries));
        $lock = fopen($busy . 'lock', 'r');
        self::assertIsResource($lock);
        $inode = fileinode($busy . 'lock');

        try {
            Config::removeCacheDirectory($this->cache);

            self::assertSame($busy_entries, self::entriesIn($busy));
            self::assertSame([], self::entriesIn($idle));
            self::assertFileExists($idle . 'lock');

            $this->end($run);
            Config::removeCacheDirectory($this->cache);

            self::assertSame([], self::entriesIn($busy));
            self::assertSame($inode, fileinode($busy . 'lock'));
        } finally {
            fclose($lock);
        }
    }

    private function write(string $relative_path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($this->path($relative_path), $contents));
    }

    private function path(string $relative_path): string
    {
        return $this->project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative_path);
    }

    private function xml(string $cache): string
    {
        return '<?xml version="1.0"?>
            <psalm
                cacheDirectory="' . $cache . '"
                allFunctionsGlobal="true"
                findUnusedCode="false"
                findUnusedBaselineEntry="false"
            >
                <projectFiles>
                    <directory name="src" />
                    <directory name="lib" />
                </projectFiles>
            </psalm>';
    }

    /** The directory of the generation of the runs for a PHP version, with a trailing separator */
    private function generation(string $php_version): string
    {
        $config = Config::loadFromXML($this->project, $this->xml($this->cache));
        $root = AnalysisGeneration::root($config, '', CacheMode::Persistent);
        $digest = PluginActivation::none()->digest;
        self::assertNotNull($root);
        self::assertNotNull($digest);
        [$major, $minor] = [(int) $php_version[0], (int) substr($php_version, 2)];

        return AnalysisGeneration::path($root, $digest, $major * 10_000 + $minor * 100);
    }

    /** @return array<array-key, int> */
    private function registry(string $php_version): array
    {
        // read-only: the registry is pinned only until it is released at the end of this method
        $registry = new CustomTaintRegistry($this->generation($php_version) . AnalysisGeneration::REGISTRY, true);
        $map = $registry->initialize(static fn(): bool => true);
        self::assertNotNull($map);

        return $map;
    }

    /** @return array{resource, resource, resource} */
    private function startRun(string $php_version, string $mode, string ...$files): array
    {
        return $this->startRunWith('persistent', $php_version, $mode, ...$files);
    }

    /**
     * @param 'persistent'|'read-only'|'memory' $cache_mode
     * @return array{resource, resource, resource}
     */
    private function startRunWith(string $cache_mode, string $php_version, string $mode, string ...$files): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                '-r',
                self::RUN,
                dirname(__DIR__) . '/autoload.php',
                $this->project,
                $this->xml($this->cache),
                $php_version,
                $mode,
                $cache_mode,
                ...$files,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        self::assertIsResource($process);
        $run = [$process, $pipes[0], $pipes[1]];
        $this->runs[] = $run;

        return $run;
    }

    /**
     * A run of ProjectAnalyzer::check() to its end
     *
     * @param 'check'|'diff' $mode
     * @param 'persistent'|'read-only'|'memory' $cache_mode
     * @return array{issues: list<string>, diff_run: bool, loads: list<string>}
     */
    private function check(string $php_version, string $mode, string $cache_mode = 'persistent'): array
    {
        $run = $this->startRunWith($cache_mode, $php_version, $mode);
        $report = self::expect($run, 'checked');
        $this->close($run);

        /** @var array{issues: list<string>, diff_run: bool, loads: list<string>} */
        return $report;
    }

    /** @return list<string> the issues of a run at 8.2 of the files with its caches in memory */
    private function coldIssues(string ...$files): array
    {
        $run = $this->startRunWith('memory', '8.2', 'analyze', ...$files);
        self::expect($run, 'bound');
        self::proceed($run);
        self::expect($run, 'scanned');
        self::proceed($run);
        $issues = self::expect($run, 'analyzed')['issues'];
        $this->end($run);

        /** @var list<string> */
        return $issues;
    }

    /**
     * @param array{resource, resource, resource} $run
     * @return array<string, mixed>
     */
    private static function expect(array $run, string $step): array
    {
        $read = [$run[2]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 120), "The run did not reach $step");
        $line = fgets($run[2]);
        self::assertIsString($line, "The run ended before $step");
        $report = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame($step, $report['step'] ?? null);
        self::assertTrue(is_array($report['taints'] ?? null));

        return $report;
    }

    /** @param array{resource, resource, resource} $run */
    private static function proceed(array $run): void
    {
        self::assertSame(strlen("continue\n"), fwrite($run[1], "continue\n"));
    }

    /** @param array{resource, resource, resource} $run */
    private function end(array $run): void
    {
        self::proceed($run);
        $this->close($run);
    }

    /** @param array{resource, resource, resource} $run */
    private function close(array $run): void
    {
        foreach ($this->runs as $i => $started) {
            if ($started[0] === $run[0]) {
                unset($this->runs[$i]);
            }
        }
        $this->runs = array_values($this->runs);
        fclose($run[1]);
        fclose($run[2]);
        self::assertSame(0, proc_close($run[0]));
    }

    /** @return list<string> the files of the generation, without the lock files, relative to it and sorted */
    private static function entriesIn(string $generation): array
    {
        if (!is_dir($generation)) {
            return [];
        }

        $entries = [];
        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $generation,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getFilename() !== 'lock' && file_exists($file->getPathname())) {
                $entries[] = substr($file->getPathname(), strlen($generation));
            }
        }
        sort($entries);

        return $entries;
    }
}

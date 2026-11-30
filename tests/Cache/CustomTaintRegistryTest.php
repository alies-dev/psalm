<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Provider\CustomTaintRegistry;
use Psalm\Type\TaintKind;
use RuntimeException;

use function bin2hex;
use function dirname;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fwrite;
use function mkdir;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rewind;
use function rmdir;
use function scandir;
use function sort;
use function stream_get_contents;
use function stream_select;
use function sys_get_temp_dir;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const STDERR;

final class CustomTaintRegistryTest extends TestCase
{
    private string $directory;
    private string $path;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-taints-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory));
        $this->path = $this->directory . DIRECTORY_SEPARATOR . 'custom_taints';
    }

    #[Override]
    protected function tearDown(): void
    {
        $files = scandir($this->directory);
        self::assertIsArray($files);
        foreach ($files as $file) {
            if ($file !== '.' && $file !== '..') {
                unlink($this->directory . DIRECTORY_SEPARATOR . $file);
            }
        }
        rmdir($this->directory);
    }

    public function testOverlappingProcessesReserveUniqueBitsWithoutOverwritingAnOpenSnapshot(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Requires replacing a file while a reader has its old descriptor open');
        }

        $script = <<<'PHP'
            require $argv[3];
            $registry = new \Psalm\Internal\Provider\CustomTaintRegistry($argv[1]);
            $snapshot = $registry->initialize(static fn(): bool => false);
            fwrite(STDOUT, count($snapshot) . "\n");
            if (fgets(STDIN) !== "reserve\n") {
                exit(1);
            }
            $unique = $registry->reserve($argv[2])['bit'];
            $shared = $registry->reserve('shared')['bit'];
            fwrite(STDOUT, "$unique:$shared\n");
            PHP;

        $workers = [];
        $reports = [];
        try {
            foreach (['first', 'second'] as $name) {
                $process = proc_open(
                    [PHP_BINARY, '-r', $script, $this->path, $name, dirname(__DIR__, 2) . '/vendor/autoload.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
                    $pipes,
                );
                self::assertIsResource($process);
                $workers[$name] = [$process, $pipes[0], $pipes[1]];
            }

            // Both processes have independently read an empty map before either can reserve a name.
            foreach ($workers as [, , $output]) {
                self::assertSame("0\n", fgets($output));
            }

            $old = fopen($this->path, 'rb');
            self::assertIsResource($old);
            try {
                $empty = stream_get_contents($old);
                self::assertIsString($empty);
                foreach ($workers as [, $input]) {
                    self::assertSame(8, fwrite($input, "reserve\n"));
                }
                foreach ($workers as $name => [, , $output]) {
                    $reports[$name] = fgets($output);
                }
                self::assertTrue(rewind($old));
                self::assertSame($empty, stream_get_contents($old));
            } finally {
                fclose($old);
            }
        } finally {
            foreach ($workers as [$process, $input, $output]) {
                fclose($input);
                fclose($output);
                proc_close($process);
            }
        }

        $map = (new CustomTaintRegistry($this->path))->initialize(static fn(): bool => true);
        self::assertNotNull($map);
        self::assertCount(3, $map);
        self::assertArrayHasKey('shared', $map);
        foreach ($reports as $name => $report) {
            self::assertArrayHasKey($name, $map);
            self::assertSame($map[$name] . ':' . $map['shared'] . "\n", $report);
        }
        $bits = $map;
        sort($bits);
        $first = 1 << TaintKind::BUILTIN_TAINT_COUNT;
        self::assertSame([$first, $first << 1, $first << 2], $bits);
    }

    public function testMissingRegistryWithEligibleArtifactsIsNotInitialized(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing or unreadable custom taint registry');
        try {
            (new CustomTaintRegistry($this->path))->initialize(static fn(): bool => true);
        } finally {
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testCorruptRegistryIsNotResetEvenWithoutEligibleArtifacts(): void
    {
        file_put_contents($this->path, 'damaged registry');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Corrupt custom taint registry');
        try {
            (new CustomTaintRegistry($this->path))->initialize(static fn(): bool => false);
        } finally {
            self::assertSame('damaged registry', file_get_contents($this->path));
        }
    }

    public function testReadOnlySessionPinsTheRegistryWithoutChangingIt(): void
    {
        $writer = new CustomTaintRegistry($this->path);
        $writer->initialize(static fn(): bool => false);
        $bit = $writer->reserve('known')['bit'];
        $before = file_get_contents($this->path);

        $reader = new CustomTaintRegistry($this->path, true);
        self::assertSame(['known' => $bit], $reader->initialize(static fn(): bool => true));
        $append_lock = fopen($this->path . '.lock', 'r+b');
        self::assertIsResource($append_lock);
        try {
            self::assertFalse(flock($append_lock, LOCK_EX | LOCK_NB));
        } finally {
            fclose($append_lock);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A writable, initialized custom taint registry is required');
        try {
            $reader->reserve('local_only');
        } finally {
            self::assertSame($before, file_get_contents($this->path));
        }
    }

    public function testWarmWriterCanReadAndReserveAnExistingTaintWhileReadOnlySessionIsPinned(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Requires selectable subprocess pipes');
        }

        $writer = new CustomTaintRegistry($this->path);
        $writer->initialize(static fn(): bool => false);
        $script = <<<'PHP'
            require $argv[2];
            $stale = new \Psalm\Internal\Provider\CustomTaintRegistry($argv[1]);
            $snapshot = $stale->initialize(static fn(): bool => true);
            fwrite(STDOUT, count($snapshot) . "\n");
            if (fgets(STDIN) !== "reserve\n") {
                exit(1);
            }
            $fresh = (new \Psalm\Internal\Provider\CustomTaintRegistry($argv[1]))
                ->initialize(static fn(): bool => true);
            $reserved = $stale->reserve('known');
            fwrite(STDOUT, $fresh['known'] . ':' . $reserved['bit'] . "\n");
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $script, $this->path, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        self::assertIsResource($process);
        $completed = false;
        $reader = null;
        try {
            self::assertSame("0\n", self::readWorkerLine($pipes[1]));
            $bit = $writer->reserve('known')['bit'];

            $reader = new CustomTaintRegistry($this->path, true);
            self::assertSame(['known' => $bit], $reader->initialize(static fn(): bool => true));
            self::assertSame(8, fwrite($pipes[0], "reserve\n"));
            self::assertSame("$bit:$bit\n", self::readWorkerLine($pipes[1]));
            $completed = true;
        } finally {
            unset($reader);
            fclose($pipes[0]);
            fclose($pipes[1]);
            if (!$completed) {
                proc_terminate($process);
            }
            $exit_code = proc_close($process);
        }

        self::assertSame(0, $exit_code);
    }

    /** @param resource $output */
    private static function readWorkerLine($output): string|false
    {
        $read = [$output];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10), 'Registry worker did not respond');
        return fgets($output);
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use RuntimeException;

use function bin2hex;
use function fclose;
use function fflush;
use function fopen;
use function fwrite;
use function random_bytes;
use function rename;
use function strlen;
use function touch;
use function unlink;

/** @internal */
final class AtomicCacheFile
{
    public static function replace(string $path, string $contents, ?int $mtime = null): void
    {
        $temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $file = @fopen($temp, 'xb');
        if ($file === false) {
            throw new RuntimeException("Could not create temporary cache file for $path");
        }

        $published = false;
        try {
            try {
                $complete = fwrite($file, $contents) === strlen($contents) && fflush($file);
            } finally {
                $closed = fclose($file);
            }

            if (!$complete || !$closed) {
                throw new RuntimeException("Could not write cache file $path");
            }
            if ($mtime !== null && !@touch($temp, $mtime)) {
                throw new RuntimeException("Could not set timestamp for cache file $path");
            }
            $published = @rename($temp, $path);
            if (!$published) {
                throw new RuntimeException("Could not publish cache file $path");
            }
        } finally {
            if (!$published) {
                @unlink($temp);
            }
        }
    }
}

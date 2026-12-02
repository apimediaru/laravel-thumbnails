<?php

namespace ApiMedia\Thumbnails\Internal\Storage;

use RuntimeException;

/** @internal */
final class ThumbnailFiles
{
    public static function directory(string $path, int $mode): void
    {
        if (! is_dir($path) && ! @mkdir($path, $mode, true) && ! is_dir($path)) {
            throw new RuntimeException('Cannot create a thumbnail directory.');
        }
    }

    /** @return resource */
    public static function lock(string $path)
    {
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open a thumbnail lock.');
        }
        if (! flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException('Cannot acquire a thumbnail lock.');
        }

        return $lock;
    }

    public static function canonicalPath(string $path): string
    {
        if (! str_starts_with($path, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Thumbnail output and state require absolute local paths.');
        }

        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }

        return rtrim(self::canonicalPath(dirname($path)), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.basename($path);
    }

    public static function contains(string $root, string $path): bool
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR);

        return rtrim($path, DIRECTORY_SEPARATOR) === $root || str_starts_with($path, $root.DIRECTORY_SEPARATOR);
    }

    public static function publish(string $destination, string $bytes, string $staging, int $mode): void
    {
        $parent = dirname($destination);
        $sourceDevice = @stat($staging);
        $targetDevice = @stat($parent);
        // PHP rename can fall back to a visible copy across filesystems.
        if ($sourceDevice === false || $targetDevice === false || $sourceDevice['dev'] !== $targetDevice['dev']
            || ! self::onSameMount($staging, $parent)) {
            throw new RuntimeException('Thumbnail staging and output must use the same filesystem mount.');
        }

        $path = $staging.'/'.bin2hex(random_bytes(16)).'.tmp';
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create a staged thumbnail file.');
        }

        try {
            try {
                $written = @fwrite($stream, $bytes) === strlen($bytes) && @fflush($stream) && @fsync($stream);
            } finally {
                $closed = @fclose($stream);
            }
            if (! $written || ! $closed || ! @chmod($path, $mode) || ! @rename($path, $destination)) {
                throw new RuntimeException('Cannot publish a complete thumbnail file.');
            }
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private static function onSameMount(string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }
        // Linux bind mounts can have matching device IDs and still reject rename with EXDEV.
        $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        if ($mounts === false) {
            return true;
        }

        return self::mountFor(self::canonicalPath($first), $mounts) === self::mountFor(self::canonicalPath($second), $mounts);
    }

    /** @param list<string> $mounts */
    private static function mountFor(string $path, array $mounts): ?string
    {
        $length = -1;
        $mountId = null;
        foreach ($mounts as $line) {
            $fields = explode(' ', $line, 6);
            $mount = strtr($fields[4], ['\\040' => ' ', '\\011' => "\t", '\\012' => "\n", '\\134' => '\\']);
            if (strlen($mount) >= $length && self::contains($mount, $path)) {
                $length = strlen($mount);
                $mountId = $fields[0];
            }
        }

        return $mountId;
    }
}

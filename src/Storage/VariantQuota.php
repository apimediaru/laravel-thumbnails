<?php

namespace ApiMedia\Thumbnails\Storage;

use ApiMedia\Thumbnails\Exceptions\VariantLimitExceeded;
use Closure;
use RuntimeException;
use Throwable;

/** @internal The caller holds the lock for the original until publication completes. */
final readonly class VariantQuota
{
    public function __construct(private string $path, private int $limit) {}

    /** @param Closure(): string $render */
    public function publish(ThumbnailTarget $target, string $variant, string $format, string $staging, Closure $render): void
    {
        $entry = hash('sha256', json_encode([$target->identity(), $variant], JSON_THROW_ON_ERROR));
        $entries = $this->reconcile();
        $reserve = ! array_key_exists($entry, $entries);
        if ($reserve && count($entries) >= $this->limit) {
            throw new VariantLimitExceeded('The original has reached its thumbnail variant limit.');
        }

        $bytes = $render();
        $localDirectory = $target->localDirectory();
        if ($reserve) {
            $entries[$entry] = $localDirectory === null ? null : $localDirectory.'/'.$variant.'.'.$format;
            $this->save($entries);
        }
        try {
            $target->publish($variant, $format, $bytes, $staging);
        } catch (Throwable $failure) {
            // An unconfirmed remote PUT can still complete after a failed existence check.
            if ($reserve && $localDirectory !== null) {
                unset($entries[$entry]);
                $this->save($entries);
            }
            throw $failure;
        }
        if ($entries[$entry] !== true) {
            $entries[$entry] = true;
            $this->save($entries);
        }
    }

    /** @return array<string, true|string|null> */
    public function reconcile(): array
    {
        $data = @file_get_contents($this->path);
        if ($data === false && self::isMissing($this->path)) {
            return [];
        }
        $entries = $data === false ? null : json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($entries)) {
            throw new RuntimeException('Cannot read the thumbnail variant quota.');
        }
        $before = $entries;
        foreach ($entries as $entry => $value) {
            if (is_string($value)) {
                if (self::isMissing($value)) {
                    unset($entries[$entry]);
                } elseif (is_file($value)) {
                    $entries[$entry] = true;
                }
            }
        }

        if ($entries !== $before) {
            $this->save($entries);
        }

        return $entries;
    }

    /** @param array<string, true|string|null> $entries */
    private function save(array $entries): void
    {
        if ($entries === []) {
            if (! @unlink($this->path)) {
                throw new RuntimeException('Cannot remove the empty thumbnail variant quota.');
            }

            return;
        }
        ThumbnailFiles::publish($this->path, json_encode($entries, JSON_THROW_ON_ERROR), dirname($this->path), 0600);
    }

    private static function isMissing(string $path): bool
    {
        clearstatcache(true, $path);
        $parent = dirname($path);
        if ($parent === $path || @lstat($path) !== false) {
            return false;
        }

        return is_dir($parent) ? is_executable($parent) : self::isMissing($parent);
    }
}

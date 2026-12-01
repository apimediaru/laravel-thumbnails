<?php

namespace ApiMedia\Thumbnails;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class ThumbnailStore
{
    public function __construct(private ImageRenderer $renderer) {}

    public function materialize(SourceImage $source, array $recipe, bool $refresh = false, bool $private = false, ?RenderLimits $limits = null): StoredThumbnail
    {
        $disk = config('thumbnails.disk');
        $public = new ThumbnailTarget(Storage::disk($disk), config('thumbnails.directory'), false);
        $target = $public;
        if ($private) {
            $privateDisk = config('thumbnails.private_disk');
            if ($privateDisk === $disk) {
                throw new RuntimeException('Private thumbnails require a separate non-public output disk.');
            }
            $target = new ThumbnailTarget(Storage::disk($privateDisk), config('thumbnails.private_directory'), true);
            $target->assertPrivateOutside($public);
        }

        $stateRoot = ThumbnailFiles::canonicalPath(config('thumbnails.state_directory') ?? storage_path('app/.thumbnail-state'));
        $state = ThumbnailFiles::canonicalPath(rtrim($stateRoot, '/').'/'.self::fingerprint($target->identity()));
        $privateOutput = $private ? $target->localDirectory() : null;
        $webRoots = [$public->localRoot(), $public->localDirectory(), public_path(), config('filesystems.disks.public.root')];
        foreach (array_filter($webRoots) as $webRoot) {
            $webRoot = ThumbnailFiles::canonicalPath($webRoot);
            if (ThumbnailFiles::contains($webRoot, $state)) {
                throw new RuntimeException('Thumbnail state must be outside public directories.');
            }
            if ($privateOutput !== null && ThumbnailFiles::contains($webRoot, $privateOutput)) {
                throw new RuntimeException('Private thumbnails must be outside public directories.');
            }
        }
        ThumbnailFiles::directory($state, 0700);

        $family = self::fingerprint(['family-v1', [$source->disk, $source->path], $recipe]);
        $pointer = $state.'/'.$family.'.latest';
        $lock = @fopen($state.'/'.$family.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open a thumbnail lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire a thumbnail lock.');
            }
            $sourceAccepted = false;
            try {
                return $source->snapshot(function (string $path, string $digest) use ($target, $family, $pointer, $state, $recipe, $refresh, $limits, &$sourceAccepted): StoredThumbnail {
                    $sourceAccepted = true;

                    return $this->renderer->withWatermark(
                        $recipe,
                        function (?string $logo, ?string $logoDigest) use ($path, $digest, $target, $family, $pointer, $state, $recipe, $refresh, $limits): StoredThumbnail {
                            $variant = self::fingerprint(['gd-v1', $family, $digest, $logoDigest]);
                            $format = $recipe['format'];
                            if (! $refresh && $target->exists($variant, $format)) {
                                $this->renderer->inspect($path, $recipe, $logo, $limits);
                            } else {
                                $target->publish($variant, $format, $this->renderer->render($path, $recipe, $logo, $limits), $state);
                            }

                            if (@file_get_contents($pointer) !== $variant) {
                                ThumbnailFiles::publish($pointer, $variant, $state, 0600);
                            }

                            return $target->file($variant, $format);
                        },
                    );
                }, requirePublic: ! $private);
            } catch (InvalidRecipe $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                // The pointer cannot prove access to the original or that it met current render limits.
                $fallback = $refresh && $limits === null && ! $failure instanceof SourceAccessDenied
                    && ($sourceAccepted || $failure instanceof MissingSource)
                    ? $this->fallback($target, $pointer, $recipe['format'])
                    : null;
                if ($fallback === null) {
                    throw $failure;
                }
                report($failure);

                return $fallback;
            }
        } finally {
            fclose($lock);
        }
    }

    private function fallback(ThumbnailTarget $target, string $pointer, string $format): ?StoredThumbnail
    {
        $variant = @file_get_contents($pointer);
        if ($variant === false || ! preg_match('/\A[a-f0-9]{64}\z/', $variant)) {
            return null;
        }
        try {
            $thumbnail = $target->file($variant, $format);

            return $thumbnail->bytes() === '' ? null : $thumbnail;
        } catch (Throwable) {
            return null;
        }
    }

    private static function fingerprint(array $record): string
    {
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
    }
}

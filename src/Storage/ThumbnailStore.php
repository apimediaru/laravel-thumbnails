<?php

namespace ApiMedia\Thumbnails\Storage;

use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;
use ApiMedia\Thumbnails\Exceptions\MissingSource;
use ApiMedia\Thumbnails\Exceptions\SourceAccessDenied;
use ApiMedia\Thumbnails\Exceptions\VariantLimitExceeded;
use ApiMedia\Thumbnails\Rendering\ImageRenderer;
use ApiMedia\Thumbnails\Rendering\RenderLimits;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class ThumbnailStore
{
    public function __construct(private ImageRenderer $renderer) {}

    public function materialize(
        SourceImage $source,
        array $recipe,
        bool $refresh = false,
        bool $private = false,
        ?RenderLimits $limits = null,
        ?int $maxVariants = null,
    ): StoredThumbnail {
        $public = ThumbnailTarget::configured(private: false);
        $target = $public;
        if ($private) {
            if (config('thumbnails.private_disk') === config('thumbnails.disk')) {
                throw new RuntimeException('Private thumbnails require a separate non-public output disk.');
            }
            $target = ThumbnailTarget::configured(private: true);
            $target->assertPrivateOutside($public);
        }
        $target->assertWritable();

        $stateRoot = ThumbnailFiles::canonicalPath(config('thumbnails.state_directory') ?? storage_path('app/.thumbnail-state'));
        $state = ThumbnailFiles::canonicalPath(rtrim($stateRoot, '/').'/'.self::fingerprint($target->identity()));
        $privateOutput = $private ? $target->localDirectory() : null;
        $webRoots = [$public->localRoot(), $public->localDirectory(), public_path(), config('filesystems.disks.public.root')];
        foreach (array_filter($webRoots) as $webRoot) {
            $webRoot = ThumbnailFiles::canonicalPath($webRoot);
            if (ThumbnailFiles::contains($webRoot, $stateRoot) || ThumbnailFiles::contains($webRoot, $state)) {
                throw new RuntimeException('Thumbnail state must be outside public directories.');
            }
            if ($privateOutput !== null && ThumbnailFiles::contains($webRoot, $privateOutput)) {
                throw new RuntimeException('Private thumbnails must be outside public directories.');
            }
        }
        ThumbnailFiles::directory($state, 0700);

        $family = self::fingerprint(['family-v1', [$source->disk, $source->path], $recipe]);
        $pointer = $state.'/'.$family.'.latest';
        $lock = ThumbnailFiles::lock($stateRoot.'/family-'.substr($family, 0, 2).'.lock');
        $originalLock = null;

        try {
            $quota = null;
            if ($maxVariants !== null) {
                $original = self::fingerprint($source->quotaIdentity());
                $originalLock = ThumbnailFiles::lock($stateRoot.'/original-'.substr($original, 0, 2).'.lock');
                $quota = new VariantQuota($stateRoot.'/'.$original.'.quota', $maxVariants);
            }
            $sourceAccepted = false;
            try {
                return $source->snapshot(function (string $path, string $digest) use ($target, $family, $pointer, $state, $recipe, $refresh, $limits, $quota, &$sourceAccepted): StoredThumbnail {
                    $sourceAccepted = true;

                    return $this->renderer->withWatermark(
                        $recipe,
                        function (?string $logo, ?string $logoDigest) use ($path, $digest, $target, $family, $pointer, $state, $recipe, $refresh, $limits, $quota): StoredThumbnail {
                            $variant = self::fingerprint(['gd-v1', $family, $digest, $logoDigest]);
                            $format = $recipe['format'];
                            if (! $refresh && $target->exists($variant, $format)) {
                                $this->renderer->inspect($path, $recipe, $logo, $limits);
                                $quota?->reconcile();
                            } elseif ($quota !== null && (! $refresh || ! $target->exists($variant, $format))) {
                                $quota->publish($target, $variant, $format, $state, fn () => $this->renderer->render($path, $recipe, $logo, $limits));
                            } else {
                                $target->publish($variant, $format, $this->renderer->render($path, $recipe, $logo, $limits), $state);
                            }

                            if (@file_get_contents($pointer) !== $variant) {
                                ThumbnailFiles::publish($pointer, $variant, $state, 0600);
                            }

                            return $target->file($variant, $format);
                        },
                    );
                }, requirePublic: ! $private, limits: $limits);
            } catch (InvalidRecipe|VariantLimitExceeded $failure) {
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
            if ($originalLock !== null) {
                fclose($originalLock);
            }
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

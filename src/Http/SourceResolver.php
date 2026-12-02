<?php

namespace ApiMedia\Thumbnails\Http;

use ApiMedia\Thumbnails\Internal\Storage\MissingSource;
use ApiMedia\Thumbnails\Internal\Storage\SourceAccessDenied;
use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
use ApiMedia\Thumbnails\InvalidRecipe;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** @internal */
final class SourceResolver
{
    private const ABILITY = 'thumbnails.view';

    /** @return array{SourceImage,bool} */
    public function resolve(string $selector, string $value): array
    {
        if ($selector === 'media') {
            $media = $this->findMedia($value);
            $this->authorize($media, null);

            return [SourceImage::from($media, http: true), true];
        }

        // A URL pathname may already be escaped before URLSearchParams encodes the query.
        if (str_contains($value, '%')) {
            if (preg_match('/%(?![0-9a-f]{2})|%(?:2f|5c)/i', $value)) {
                throw new InvalidRecipe('Invalid percent encoding in the source path.');
            }
            $value = rawurldecode($value);
        }
        if (! str_starts_with($value, '/') || strpbrk($value, '\\%?#:') !== false || preg_match('/\p{C}/u', $value) !== 0
            || array_intersect(['', '.', '..'], explode('/', substr($value, 1))) !== []) {
            throw new InvalidRecipe('Expected an unambiguous path from the site root.');
        }

        $mapping = $this->matchingPath($value);
        if ($mapping === null) {
            throw new MissingSource('No thumbnail source namespace matches this path.');
        }
        [$path, $disk, $private] = $mapping;
        if ($private) {
            $this->authorize($path, $disk);
        }

        return [SourceImage::from($path, $disk, http: true), $private];
    }

    private function findMedia(string $value): Media
    {
        $class = config('media-library.media_model', Media::class);
        $model = is_string($class) && is_a($class, Media::class, true) ? new $class : null;
        if ($model?->getKeyType() === 'string') {
            if (! preg_match('/\A[a-z0-9][a-z0-9._-]{0,127}\z/i', $value)) {
                throw new InvalidRecipe('Expected a media identifier.');
            }
            $id = $value;
        } else {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || (string) $id !== $value) {
                throw new InvalidRecipe('Expected a positive media ID.');
            }
        }

        try {
            $media = $model?->resolveRouteBinding($id, $model->getKeyName());

            return $media instanceof Media ? $media : throw new MissingSource('Media does not exist.');
        } catch (ModelNotFoundException $error) {
            throw new MissingSource('Media does not exist.', previous: $error);
        }
    }

    /** @return ?array{string,string,bool} */
    private function matchingPath(string $value): ?array
    {
        $length = -1;
        $mapping = null;
        foreach ([true, false] as $private) {
            $paths = Config::array($private ? 'thumbnails.http.protected_paths' : 'thumbnails.http.public_paths');
            foreach ($paths as $prefix => $disk) {
                $prefix = rtrim($prefix, '/');
                if (strlen($prefix) <= $length || ($value !== $prefix && ! str_starts_with($value, $prefix.'/'))) {
                    continue;
                }
                $length = strlen($prefix);
                $mapping = $value === $prefix ? null : [substr($value, $length + 1), $disk, $private];
            }
        }

        return $mapping;
    }

    private function authorize(string|Media $source, ?string $disk): void
    {
        if (! Gate::has(self::ABILITY) || ! Gate::allows(self::ABILITY, [$source, $disk])) {
            throw new SourceAccessDenied('The thumbnail source is not authorized.');
        }
    }
}

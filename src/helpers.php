<?php

use ApiMedia\Thumbnails\ThumbnailRequest;
use ApiMedia\Thumbnails\Thumbnails;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

function thumb(string|Media|null $source, ?string $query = null, ?string $disk = null, string|Closure|null $placeholder = null): ThumbnailRequest
{
    return app(Thumbnails::class)->for(...func_get_args());
}

function thumb_url(string|Media|null $source, ?string $query = null, ?string $disk = null, string|Closure|null $placeholder = null): ?string
{
    return thumb(...func_get_args())->url();
}

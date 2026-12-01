<?php

namespace ApiMedia\Thumbnails;

use Closure;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class Thumbnails
{
    private string|Closure|null $defaultPlaceholder;

    public function __construct()
    {
        $this->defaultPlaceholder = static fn (): ?string => config('thumbnails.placeholder');
    }

    public function setDefaultPlaceholder(string|Closure|null $placeholder): void
    {
        $this->defaultPlaceholder = $placeholder;
    }

    public function for(string|Media|null $source, ?string $query = null, ?string $disk = null, string|Closure|null $placeholder = null): ThumbnailRequest
    {
        return new ThumbnailRequest($source, func_num_args() >= 4 ? $placeholder : $this->defaultPlaceholder, $query, $disk);
    }
}

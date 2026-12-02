<?php

namespace ApiMedia\Thumbnails\Internal\Storage;

use Illuminate\Filesystem\FilesystemAdapter;
use LogicException;

/** @internal */
final readonly class StoredThumbnail
{
    public function __construct(
        private FilesystemAdapter $disk,
        private string $path,
        private string $format,
        private bool $private,
    ) {}

    public function url(): string
    {
        if ($this->private) {
            throw new LogicException('A private thumbnail requires an authorized response.');
        }

        return $this->disk->url($this->path);
    }

    public function bytes(): string
    {
        return $this->disk->getDriver()->read($this->path);
    }

    public function contentType(): string
    {
        return 'image/'.$this->format;
    }
}

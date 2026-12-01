<?php

namespace ApiMedia\Thumbnails;

use Closure;
use LogicException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stringable;
use Throwable;

final class ThumbnailRequest implements Stringable
{
    public function __construct(private readonly string|Media|null $source, private string|Closure|null $placeholder) {}

    public function width(int $width, bool $upscale = false): static
    {
        return clone $this;
    }

    public function cover(int $width, int $height, Position|Focus $position = Position::Center, bool $upscale = false): static
    {
        return clone $this;
    }

    public function watermark(string $name, Position $position = Position::BottomRight): static
    {
        return clone $this;
    }

    public function placeholder(string|Closure|null $placeholder): static
    {
        $branch = clone $this;
        $branch->placeholder = $placeholder;

        return $branch;
    }

    public function url(bool $refresh = false): ?string
    {
        $this->requireEmptySource();

        return $this->resolvePlaceholder();
    }

    private function resolvePlaceholder(): ?string
    {
        try {
            return $this->placeholder instanceof Closure ? ($this->placeholder)() : $this->placeholder;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    // @phpstan-ignore return.unusedType (The public bytes contract includes rendered image data.)
    public function bytes(): ?string
    {
        $this->requireEmptySource();

        return null;
    }

    public function __toString(): string
    {
        return $this->url() ?? '';
    }

    private function requireEmptySource(): void
    {
        if ($this->source !== null) {
            throw new LogicException('Rendering thumbnails from a non-null source is not implemented yet.');
        }
    }
}

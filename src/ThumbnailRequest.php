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
        return $this;
    }

    public function height(int $height, bool $upscale = false): static
    {
        return $this;
    }

    public function contain(int $width, int $height, bool $upscale = false): static
    {
        return $this;
    }

    public function cover(int $width, int $height, Position|Focus $position = Position::Center, bool $upscale = false): static
    {
        return $this;
    }

    public function pad(int $width, int $height, string $background = '#ffffff', Position $position = Position::Center, bool $upscale = false): static
    {
        return $this;
    }

    public function stretch(int $width, int $height): static
    {
        return $this;
    }

    public function crop(int $x, int $y, int $width, int $height): static
    {
        return $this;
    }

    public function rotate(Rotation $rotation): static
    {
        return $this;
    }

    public function flip(Axis $axis): static
    {
        return $this;
    }

    public function brightness(int $amount): static
    {
        return $this;
    }

    public function contrast(float $amount): static
    {
        return $this;
    }

    public function gamma(float $gamma): static
    {
        return $this;
    }

    public function colorize(int $red, int $green, int $blue): static
    {
        return $this;
    }

    public function greyscale(): static
    {
        return $this;
    }

    public function sepia(): static
    {
        return $this;
    }

    public function blur(int $amount): static
    {
        return $this;
    }

    public function sharpen(float $amount): static
    {
        return $this;
    }

    public function pixelate(int $amount): static
    {
        return $this;
    }

    public function background(string $color): static
    {
        return $this;
    }

    public function border(int $width, string $color): static
    {
        return $this;
    }

    public function watermark(string $name, Position $position = Position::BottomRight): static
    {
        return $this;
    }

    public function format(Format $format): static
    {
        return $this;
    }

    public function quality(int $quality): static
    {
        return $this;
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

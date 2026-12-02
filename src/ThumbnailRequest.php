<?php

namespace ApiMedia\Thumbnails;

use ApiMedia\Thumbnails\Enums\Axis;
use ApiMedia\Thumbnails\Enums\Format;
use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Enums\Rotation;
use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;
use ApiMedia\Thumbnails\Rendering\ImageRenderer;
use ApiMedia\Thumbnails\Rendering\Recipe;
use ApiMedia\Thumbnails\Storage\SourceImage;
use ApiMedia\Thumbnails\Storage\ThumbnailStore;
use ApiMedia\Thumbnails\ValueObjects\Focus;
use Closure;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stringable;
use Throwable;

final class ThumbnailRequest implements Stringable
{
    /** @var list<array<string,mixed>> */
    private array $operations = [];

    public function __construct(
        private readonly string|Media|null $source,
        private string|Closure|null $placeholder,
        private readonly ?string $query = null,
        private readonly ?string $disk = null,
    ) {}

    private function with(array $fields): static
    {
        if ($this->source === null) {
            return $this;
        }
        $branch = clone $this;
        $branch->operations[] = $fields;

        return $branch;
    }

    public function width(int $width, bool $upscale = false): static
    {
        return $this->with(['w' => $width, 'upscale' => (int) $upscale]);
    }

    public function height(int $height, bool $upscale = false): static
    {
        return $this->with(['h' => $height, 'upscale' => (int) $upscale]);
    }

    public function contain(int $width, int $height, bool $upscale = false): static
    {
        return $this->with(['fit' => 'contain', 'w' => $width, 'h' => $height, 'upscale' => (int) $upscale]);
    }

    public function cover(int $width, int $height, Position|Focus $position = Position::Center, bool $upscale = false): static
    {
        $anchor = $position instanceof Focus
            ? ['focus' => [$position->xPercent, $position->yPercent]]
            : ['pos' => $position->value];

        return $this->with(['fit' => 'cover', 'w' => $width, 'h' => $height, 'upscale' => (int) $upscale, ...$anchor]);
    }

    public function pad(int $width, int $height, string $background = '#ffffff', Position $position = Position::Center, bool $upscale = false): static
    {
        return $this->with(['fit' => 'pad', 'w' => $width, 'h' => $height, 'pos' => $position->value, 'pad-bg' => $background, 'upscale' => (int) $upscale]);
    }

    public function stretch(int $width, int $height): static
    {
        return $this->with(['fit' => 'stretch', 'w' => $width, 'h' => $height]);
    }

    public function crop(int $x, int $y, int $width, int $height): static
    {
        return $this->with(['crop' => [$x, $y, $width, $height]]);
    }

    public function rotate(Rotation $rotation): static
    {
        return $this->with(['rotate' => $rotation->value]);
    }

    public function flip(Axis $axis): static
    {
        return $this->with(['flip' => $axis->value]);
    }

    public function brightness(int $amount): static
    {
        return $this->with(['brightness' => $amount]);
    }

    public function contrast(float $amount): static
    {
        return $this->with(['contrast' => $amount]);
    }

    public function gamma(float $gamma): static
    {
        return $this->with(['gamma' => $gamma]);
    }

    public function colorize(int $red, int $green, int $blue): static
    {
        return $this->with(['colorize' => [$red, $green, $blue]]);
    }

    public function greyscale(): static
    {
        return $this->with(['greyscale' => 1]);
    }

    public function sepia(): static
    {
        return $this->with(['sepia' => 1]);
    }

    public function blur(int $amount): static
    {
        return $this->with(['blur' => $amount]);
    }

    public function sharpen(float $amount): static
    {
        return $this->with(['sharpen' => $amount]);
    }

    public function pixelate(int $amount): static
    {
        return $this->with(['pixelate' => $amount]);
    }

    public function background(string $color): static
    {
        return $this->with(['background' => $color]);
    }

    public function border(int $width, string $color): static
    {
        return $this->with(['border' => [$width, $color]]);
    }

    public function watermark(string $name, Position $position = Position::BottomRight): static
    {
        return $this->with(['watermark' => $name, 'watermark-pos' => $position->value]);
    }

    public function format(Format $format): static
    {
        return $this->with(['format' => $format->value]);
    }

    public function quality(int $quality): static
    {
        return $this->with(['quality' => $quality]);
    }

    public function placeholder(string|Closure|null $placeholder): static
    {
        $branch = clone $this;
        $branch->placeholder = $placeholder;

        return $branch;
    }

    public function url(bool $refresh = false): ?string
    {
        if ($this->source !== null) {
            $recipe = Recipe::normalize($this->query, $this->operations);
            $source = SourceImage::from($this->source, $this->disk);
            try {
                return app(ThumbnailStore::class)->materialize($source, $recipe, refresh: $refresh)->url();
            } catch (InvalidRecipe $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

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

    public function bytes(): ?string
    {
        if ($this->source === null) {
            return null;
        }
        $recipe = Recipe::normalize($this->query, $this->operations);
        $source = SourceImage::from($this->source, $this->disk);
        try {
            return $source->snapshot(fn (string $path): string => app(ImageRenderer::class)->withWatermark(
                $recipe,
                fn (?string $logo): string => app(ImageRenderer::class)->render($path, $recipe, $logo),
            ));
        } catch (InvalidRecipe $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function __toString(): string
    {
        return $this->url() ?? '';
    }
}

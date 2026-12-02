<?php

namespace ApiMedia\Thumbnails\Internal\Rendering;

use ApiMedia\Thumbnails\Format;
use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
use ApiMedia\Thumbnails\InvalidRecipe;
use Closure;
use GdImage;
use RuntimeException;
use Spatie\Image\Drivers\Gd\GdDriver;
use Spatie\Image\Enums\AlignPosition;
use Spatie\Image\Enums\FlipDirection;
use Spatie\Image\Enums\Orientation;
use Spatie\Image\Exceptions\CouldNotLoadImage;

/** @internal Accepts normalized recipes and local snapshots. */
class ImageRenderer
{
    // Bound derived surfaces even for trusted PHP recipes with extreme aspect ratios.
    private const MAX_SURFACE_PIXELS = 8192 * 8192;

    /**
     * @template T
     *
     * @param  Closure(?string,?string): T  $use
     * @return T
     */
    public function withWatermark(array $recipe, Closure $use): mixed
    {
        if (! isset($recipe['watermark'])) {
            return $use(null, null);
        }
        $logo = config('thumbnails.watermarks', [])[$recipe['watermark']] ?? null;
        if (! is_string($logo) || ! str_starts_with($logo, DIRECTORY_SEPARATOR)) {
            throw new InvalidRecipe('A registered watermark must have an absolute local path.');
        }

        return SourceImage::from($logo)->snapshot($use);
    }

    public function inspect(string $path, array $recipe, ?string $logo = null, ?RenderLimits $limits = null): void
    {
        $this->plan($path, $recipe, $logo, $limits);
    }

    public function render(string $path, array $recipe, ?string $logo = null, ?RenderLimits $limits = null): string
    {
        [$image, $geometry] = $this->plan($path, $recipe, $logo, $limits);
        $image->loadFile($path, autoRotate: false);
        imagepalettetotruecolor($image->image());
        $image->autoRotate();
        if (isset($recipe['rotate'])) {
            $image->orientation(Orientation::from($recipe['rotate']));
        }
        imagealphablending($image->image(), false);
        imagesavealpha($image->image(), true);

        if (isset($recipe['flip'])) {
            $image->flip(FlipDirection::from($recipe['flip']));
        }
        if (isset($recipe['crop'])) {
            [$x, $y, $width, $height] = $recipe['crop'];
            $image->manualCrop($width, $height, $x, $y);
        }
        if ($geometry->resize !== null) {
            $image->resize(...$geometry->resize);
        }
        if ($geometry->cover !== null) {
            $image->manualCrop(...$geometry->cover);
        }
        if (($recipe['fit'] ?? null) === 'pad') {
            $image->resizeCanvas($recipe['w'], $recipe['h'], AlignPosition::from($recipe['pos']), backgroundColor: $recipe['pad-bg']);
        }

        $this->applyEffects($image, $recipe);
        if (isset($recipe['background'])) {
            $image->background($recipe['background']);
        }
        if (isset($recipe['border'])) {
            $this->drawBorder($image->image(), ...$recipe['border']);
        }
        if ($logo !== null) {
            $this->drawWatermark($image, $logo, AlignPosition::from($recipe['watermark-pos']));
        }

        return $this->encode($image->image(), Format::from($recipe['format']), $recipe['quality'] ?? null);
    }

    /** @return array{GdDriver,ImageGeometry} */
    private function plan(string $path, array $recipe, ?string $logo, ?RenderLimits $limits): array
    {
        $limits ??= new RenderLimits(self::MAX_SURFACE_PIXELS, self::MAX_SURFACE_PIXELS, PHP_INT_MAX);
        [$width, $height] = $this->sourceSize($path, $limits);
        $image = new GdDriver;
        $image->setExif($path);
        if (in_array($image->exif()['Orientation'] ?? null, [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }
        if (in_array($recipe['rotate'] ?? null, [90, 270], true)) {
            [$width, $height] = [$height, $width];
        }
        if ($logo !== null) {
            $this->sourceSize($logo, $limits);
        }

        return [$image, ImageGeometry::plan($width, $height, $recipe, $limits)];
    }

    /** @return array{int,int} */
    private function sourceSize(string $path, RenderLimits $limits): array
    {
        $size = @getimagesize($path);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw CouldNotLoadImage::make($path);
        }
        [$width, $height] = $size;
        $limits->checkSource($width, $height);

        return [$width, $height];
    }

    private function applyEffects(GdDriver $image, array $recipe): void
    {
        foreach (['brightness', 'contrast', 'gamma', 'colorize', 'greyscale', 'sepia', 'blur', 'sharpen', 'pixelate'] as $effect) {
            if (! isset($recipe[$effect])) {
                continue;
            }
            $value = $recipe[$effect];
            $arguments = match ($effect) {
                'greyscale', 'sepia' => [],
                'colorize' => $value,
                'contrast' => [(int) $value],
                default => [$value],
            };
            $image->{$effect}(...$arguments);
        }
    }

    private function drawBorder(GdImage $image, int $thickness, string $color): void
    {
        $right = imagesx($image) - 1;
        $bottom = imagesy($image) - 1;
        $rgb = (int) hexdec(substr($color, 1));
        imagefilledrectangle($image, 0, 0, $right, $thickness - 1, $rgb);
        imagefilledrectangle($image, 0, $bottom - $thickness + 1, $right, $bottom, $rgb);
        imagefilledrectangle($image, 0, 0, $thickness - 1, $bottom, $rgb);
        imagefilledrectangle($image, $right - $thickness + 1, 0, $right, $bottom, $rgb);
    }

    private function drawWatermark(GdDriver $image, string $path, AlignPosition $position): void
    {
        $logo = (new GdDriver)->loadFile($path);
        $size = $logo->getSize()->align($position);
        $offset = $image->getSize()->align($position)->relativePosition($size);
        // GD's native blend keeps the result transparent underneath a transparent logo.
        imagealphablending($image->image(), true);
        imagecopy($image->image(), $logo->image(), $offset->x, $offset->y, 0, 0, $size->width, $size->height);
    }

    private function encode(GdImage $image, Format $format, ?int $quality): string
    {
        [$codec, $type] = match ($format) {
            Format::Jpeg => [IMG_JPG, IMAGETYPE_JPEG],
            Format::Png => [IMG_PNG, IMAGETYPE_PNG],
            Format::Webp => [IMG_WEBP, IMAGETYPE_WEBP],
        };
        if ((imagetypes() & $codec) === 0) {
            throw new RuntimeException("GD does not support encoding {$format->value}.");
        }
        $output = tmpfile();
        if ($output === false) {
            throw new RuntimeException('Cannot open a temporary thumbnail output.');
        }
        try {
            imagesavealpha($image, true);
            $written = match ($format) {
                Format::Jpeg => imagejpeg($image, $output, $quality ?? -1),
                Format::Png => imagepng($image, $output),
                Format::Webp => imagewebp($image, $output, $quality === 100 ? IMG_WEBP_LOSSLESS : ($quality ?? -1)),
            };
            $bytes = $written && rewind($output) ? stream_get_contents($output) : false;
            $encodedSize = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($encodedSize === false || array_slice($encodedSize, 0, 3) !== [imagesx($image), imagesy($image), $type]) {
                throw new RuntimeException("GD did not write a valid {$format->value} thumbnail.");
            }

            return $bytes;
        } finally {
            fclose($output);
        }
    }
}

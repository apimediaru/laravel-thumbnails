<?php

namespace ApiMedia\Thumbnails\Rendering;

use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;

/** @internal Plan the same checked dimensions for preflight and rendering. */
final readonly class ImageGeometry
{
    /**
     * @param  array{int,int}|null  $resize
     * @param  array{int,int,int,int}|null  $cover  Width, height and origin.
     */
    private function __construct(public ?array $resize, public ?array $cover) {}

    public static function plan(int $width, int $height, array $recipe, RenderLimits $limits): self
    {
        if (isset($recipe['crop'])) {
            [$x, $y, $cropWidth, $cropHeight] = $recipe['crop'];
            if ($x > $width - $cropWidth || $y > $height - $cropHeight) {
                throw new InvalidRecipe('The crop rectangle lies outside the oriented image.');
            }
            $limits->checkOutput($cropWidth, $cropHeight);
            [$width, $height] = [$cropWidth, $cropHeight];
        }

        $resize = $cover = null;
        if (isset($recipe['w']) || isset($recipe['h'])) {
            [$w, $h] = [$recipe['w'] ?? null, $recipe['h'] ?? null];
            $fit = $recipe['fit'] ?? null;
            $upscale = $recipe['upscale'] ?? false;
            if ($fit === 'stretch') {
                [$resizedWidth, $resizedHeight] = [$w, $h];
            } else {
                $scale = match (true) {
                    $fit === 'cover' => max($w / $width, $h / $height),
                    $w === null => $h / $height,
                    $h === null => $w / $width,
                    default => min($w / $width, $h / $height),
                };
                $resizeScale = $upscale ? $scale : min(1, $scale);
                $resizedWidth = self::dimension($width * $resizeScale);
                $resizedHeight = self::dimension($height * $resizeScale);
            }
            if ($resizedWidth !== $width || $resizedHeight !== $height) {
                $limits->checkOutput($resizedWidth, $resizedHeight);
                $resize = [$resizedWidth, $resizedHeight];
            }

            [$width, $height] = [$resizedWidth, $resizedHeight];
            if ($fit === 'cover') {
                if (! $upscale && $scale > 1) {
                    $w = self::dimension($w / $scale);
                    $h = self::dimension($h / $scale);
                }
                [$focusX, $focusY] = $recipe['focus'];
                $cover = [$w, $h, self::offset($width, $w, $focusX), self::offset($height, $h, $focusY)];
                [$width, $height] = [$w, $h];
            } elseif ($fit === 'pad') {
                [$width, $height] = [$w, $h];
            }
        }

        $limits->checkOutput($width, $height);
        if (($recipe['border'][0] ?? 0) > intdiv(min($width, $height), 2)) {
            throw new InvalidRecipe('The border exceeds half the shorter output side.');
        }

        return new self($resize, $cover);
    }

    private static function dimension(float $value): int
    {
        return max(1, (int) round($value));
    }

    private static function offset(int $surface, int $crop, float $focus): int
    {
        return (int) floor(max(0, min($surface - $crop, $surface * $focus / 100 - $crop / 2)));
    }
}

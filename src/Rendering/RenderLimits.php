<?php

namespace ApiMedia\Thumbnails\Rendering;

use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;

/** @internal Check bounds before allocating the decoder, intermediate and output surfaces. */
final readonly class RenderLimits
{
    public function __construct(public int $inputPixels, public int $outputPixels, public int $side, public ?int $inputBytes = null) {}

    public function checkSource(int $width, int $height): void
    {
        if ($width * $height > $this->inputPixels) {
            throw new InvalidRecipe('Source exceeds the pixel limit.');
        }
    }

    public function checkOutput(int $width, int $height): void
    {
        if (max($width, $height) > $this->side || $width * $height > $this->outputPixels) {
            throw new InvalidRecipe('Result exceeds the size limit.');
        }
    }
}

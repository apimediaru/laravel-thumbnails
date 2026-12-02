<?php

namespace ApiMedia\Thumbnails\ValueObjects;

use InvalidArgumentException;

final readonly class Focus
{
    private function __construct(public float $xPercent, public float $yPercent) {}

    public static function at(float $xPercent, float $yPercent): self
    {
        foreach ([$xPercent, $yPercent] as $percent) {
            if (! is_finite($percent) || $percent < 0 || $percent > 100) {
                throw new InvalidArgumentException('Focus coordinates must be between 0 and 100.');
            }
        }

        return new self($xPercent, $yPercent);
    }
}

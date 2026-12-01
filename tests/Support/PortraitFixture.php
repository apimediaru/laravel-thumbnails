<?php

namespace ApiMedia\Thumbnails\Tests\Support;

final class PortraitFixture
{
    /** A red/green/blue band inside a black frame identifies the crop on both axes. */
    public static function write(string $path, int $height): void
    {
        $image = imagecreatetruecolor(400, $height);
        foreach ([0xFF0000, 0x00FF00, 0x0000FF] as $i => $color) {
            imagefilledrectangle($image, 130, $i * intdiv($height, 3), 269, ($i + 1) * intdiv($height, 3) - 1, $color);
        }
        imagepng($image, $path);
    }
}

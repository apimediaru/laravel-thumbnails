<?php

use ApiMedia\Thumbnails\Enums\Format;
use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Enums\Rotation;
use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;

beforeEach(function (): void {
    $this->effectDirectory = sys_get_temp_dir().'/thumbnail-effects-'.bin2hex(random_bytes(8));
    mkdir($this->effectDirectory);
    $this->effectSource = "$this->effectDirectory/source.png";
});

afterEach(function (): void {
    foreach (glob("$this->effectDirectory/*") as $path) {
        unlink($path);
    }
    rmdir($this->effectDirectory);
});

function writeEffectFixture(string $path, int $width, int $height, Closure $color): void
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            imagesetpixel($image, $x, $y, $color($x, $y));
        }
    }
    imagepng($image, $path);
}

it('runs the corrections in order before an internal border and the positioned watermark', function (): void {
    writeEffectFixture($this->effectSource, 7, 5, fn (int $x, int $y): int => $x < 2 ? 0x7F000000 : (0x003344 | ($x * 25 + $y * 14) << 16));
    $logo = "$this->effectDirectory/logo.png";
    writeEffectFixture($logo, 2, 1, fn (): int => 0x29B866);
    config(['thumbnails.watermarks' => ['brand' => $logo]]);

    $base = thumb($this->effectSource)->sharpen(20)->brightness(12)->blur(1)->contrast(18)
        ->colorize(4, -3, 8)->greyscale()->gamma(1.4)->sepia()->pixelate(2)->format(Format::Png)->background('#05111f');
    $image = imagecreatefromstring($base->watermark('brand')->bytes());
    expect([imagesx($image), imagesy($image)])->toBe([7, 5])
        ->and(imagecolorat($image, 0, 0))->toBe(0x05111F)
        ->and(imagecolorat($image, 4, 1))->toBe(0xE3BF95)
        ->and(imagecolorat($image, 6, 4))->toBe(0x29B866);

    $fixed = $base->watermark('brand', Position::TopLeft)->border(1, '#ffffff')->bytes();
    expect($fixed)->toBeString()
        ->and(thumb($this->effectSource, 'format=png&border=1,ffffff&watermark=brand&watermark-pos=top-left&background=%2305111f&pixelate=2&sharpen=20&blur=1&sepia=1&greyscale=1&colorize=4,-3,8&gamma=1.4&contrast=18&brightness=12')->bytes())->toBe($fixed);
    $framed = imagecreatefromstring($fixed);
    expect([imagesx($framed), imagesy($framed)])->toBe([7, 5])
        ->and(imagecolorat($framed, 0, 0))->toBe(0x29B866)
        ->and(imagecolorat($framed, 6, 0))->toBe(0xFFFFFF)
        ->and(imagecolorat($framed, 6, 4))->toBe(0xFFFFFF)
        ->and(imagecolorat($framed, 3, 4))->toBe(0xFFFFFF)
        ->and(imagecolorat($framed, 0, 3))->toBe(0xFFFFFF)
        ->and(imagecolorat($framed, 1, 1))->toBe(imagecolorat($image, 1, 1));
    expect(fn () => $base->border(3, 'ffffff')->bytes())->toThrow(InvalidRecipe::class, 'half the shorter output side');
    expect(fn () => $base->watermark('unregistered')->bytes())->toThrow(InvalidRecipe::class, 'Unknown watermark');
});

it('preserves transparency through geometry and a transparent logo while filtering padding fields', function (): void {
    writeEffectFixture($this->effectSource, 2, 2, fn (int $x): int => $x === 0 ? 0x7F000000 : 0x400080FF);
    $logo = "$this->effectDirectory/translucent.png";
    writeEffectFixture($logo, 2, 1, fn (int $x): int => $x === 0 ? 0x7F000000 : 0x00FF00);
    config(['thumbnails.watermarks' => ['alpha' => $logo]]);

    $bytes = thumb($this->effectSource)->format(Format::Png)->rotate(Rotation::Clockwise90)->pad(4, 4, '303030')
        ->brightness(12)->watermark('alpha', Position::Left)->bytes();
    expect($bytes)->toBeString();
    $image = imagecreatefromstring($bytes);
    expect(imagecolorat($image, 0, 0))->toBe(0x4F4F4F)
        ->and(imagecolorat($image, 0, 2))->toBe(0x4F4F4F)
        ->and(imagecolorat($image, 1, 2))->toBe(0x00FF00)
        ->and(imagecolorat($image, 1, 1) >> 24)->toBe(127)
        ->and(imagecolorat($image, 2, 2) >> 24)->toBe(64);

    $onTransparent = imagecreatefromstring(thumb($this->effectSource)->format(Format::Png)->watermark('alpha', Position::TopLeft)->bytes());
    expect(imagecolorat($onTransparent, 0, 0) >> 24)->toBe(127)
        ->and(imagecolorat($onTransparent, 1, 0))->toBe(0x00FF00);
});

it('uses independent format and quality defaults and keeps PNG pixels and bytes lossless', function (): void {
    writeEffectFixture($this->effectSource, 64, 48, fn (int $x, int $y): int => (($x * 17 + $y * 5) & 255) << 16 | (($x * 9 + $y * 19) & 255) << 8 | (($x * 21 + $y * 3) & 255));
    $base = thumb($this->effectSource);
    config(['thumbnails.format' => 'webp', 'thumbnails.quality' => 15]);
    $default = $base->bytes();
    $jpegLow = $base->format(Format::Jpeg)->bytes();
    $webpHigh = $base->quality(95)->bytes();
    $png = $base->format(Format::Png)->bytes();
    expect($default)->toBe(thumb($this->effectSource, 'f=webp&q=15')->bytes())
        ->and($jpegLow)->toBe(thumb($this->effectSource, 'f=jpg&q=15')->bytes())
        ->and($webpHigh)->toBe(thumb($this->effectSource, 'format=webp&quality=95')->bytes())
        ->and(array_slice(getimagesizefromstring($default), 0, 3))->toBe([64, 48, IMAGETYPE_WEBP])
        ->and(array_slice(getimagesizefromstring($jpegLow), 0, 3))->toBe([64, 48, IMAGETYPE_JPEG])
        ->and(array_slice(getimagesizefromstring($png), 0, 3))->toBe([64, 48, IMAGETYPE_PNG]);

    config(['thumbnails.quality' => 95]);
    $jpegHigh = $base->format(Format::Jpeg)->bytes();
    expect($base->bytes())->toBe($webpHigh)
        ->and($base->format(Format::Png)->bytes())->toBe($png)
        ->and(imagecolorat(imagecreatefromstring($png), 13, 17))->toBe(0x32B844)
        ->and(imagecolorat(imagecreatefromstring($default), 13, 17))->not->toBe(imagecolorat(imagecreatefromstring($webpHigh), 13, 17))
        ->and(imagecolorat(imagecreatefromstring($jpegLow), 13, 17))->not->toBe(imagecolorat(imagecreatefromstring($jpegHigh), 13, 17));
    expect(fn () => $base->format(Format::Png)->quality(0)->bytes())->toThrow(InvalidRecipe::class, 'PNG');
    expect(fn () => thumb($this->effectSource, 'format=png&q=95')->bytes())->toThrow(InvalidRecipe::class, 'PNG');
});

it('encodes alpha for PNG and WebP and composites JPEG onto its default background', function (): void {
    writeEffectFixture($this->effectSource, 32, 16, fn (int $x): int => $x < 16 ? 0x7F000000 : 0x0080FF);
    $base = thumb($this->effectSource);
    $webp = imagecreatefromstring($base->format(Format::Webp)->quality(100)->bytes());
    $png = imagecreatefromstring($base->format(Format::Png)->bytes());
    $jpeg = imagecreatefromstring($base->format(Format::Jpeg)->quality(95)->bytes());
    expect(imagecolorat($webp, 7, 7) >> 24)->toBe(127)
        ->and(imagecolorat($png, 7, 7) >> 24)->toBe(127)
        ->and(imagecolorat($webp, 23, 7))->toBe(0x0080FF)
        ->and(imagecolorat($png, 23, 7))->toBe(0x0080FF)
        ->and(imagecolorat($jpeg, 7, 7))->toBe(0xFFFFFF);
});

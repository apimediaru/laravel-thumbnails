<?php

use Spatie\Image\Drivers\Gd\GdDriver;
use Spatie\Image\Enums\AlignPosition;
use Spatie\Image\Enums\BorderType;
use Spatie\Image\Enums\Constraint;
use Spatie\Image\Enums\CropPosition;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Enums\FlipDirection;
use Spatie\Image\Enums\ImageDriver;
use Spatie\Image\Enums\Orientation;
use Spatie\Image\Image;

beforeEach(function (): void {
    if (! extension_loaded('gd') || ! gd_info()['PNG Support']) {
        $this->markTestSkipped('Geometry probes require GD with PNG support.');
    }

    $this->geometryDirectory = sys_get_temp_dir().'/thumbnail-geometry-'.bin2hex(random_bytes(8));
    mkdir($this->geometryDirectory);
    $this->grid = "$this->geometryDirectory/grid.png";
    geometryFixture($this->grid, 7, 5, fn (int $x, int $y): int => (($x + 1) * 16 << 16) | (($y + 1) * 16 << 8) | 0x80);
});

afterEach(function (): void {
    if (isset($this->geometryDirectory)) {
        foreach (glob("$this->geometryDirectory/*") as $path) {
            unlink($path);
        }
        rmdir($this->geometryDirectory);
    }
});

function geometryFixture(string $path, int $width, int $height, Closure $color): void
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

function geometryLoad(string $path, ImageDriver $driver = ImageDriver::Gd): Image
{
    return Image::useImageDriver($driver)->loadFile($path);
}

function geometrySize(Image $image): array
{
    return [$image->getWidth(), $image->getHeight()];
}

it('crops all nine anchors and distinguishes a fractional focus from the center', function (): void {
    $expectedCorners = [
        'TopLeft' => [0x101080, 0x402080],
        'Top' => [0x201080, 0x502080],
        'TopRight' => [0x401080, 0x702080],
        'Left' => [0x102080, 0x403080],
        'Center' => [0x202080, 0x503080],
        'Right' => [0x402080, 0x703080],
        'BottomLeft' => [0x104080, 0x405080],
        'Bottom' => [0x204080, 0x505080],
        'BottomRight' => [0x404080, 0x705080],
    ];

    foreach (CropPosition::cases() as $position) {
        $image = geometryLoad($this->grid)->crop(4, 2, $position);
        expect(geometrySize($image))->toBe([4, 2])
            ->and([imagecolorat($image->image(), 0, 0), imagecolorat($image->image(), 3, 1)])->toBe($expectedCorners[$position->name]);
    }

    $center = geometryLoad($this->grid)->crop(3, 5);
    $focus = geometryLoad($this->grid)->manualCrop(3, 5, 1, 0);
    $right = geometryLoad($this->grid)->focalCrop(3, 5, 7, 0);
    expect(imagecolorat($center->image(), 0, 0))->toBe(0x301080)
        ->and(imagecolorat($focus->image(), 0, 0))->toBe(0x201080)
        ->and(imagecolorat($right->image(), 0, 0))->toBe(0x501080);
});

it('covers the landscape and portrait examples with the expected top-anchored pixels', function (): void {
    $landscape = "$this->geometryDirectory/landscape.png";
    geometryFixture($landscape, 400, 150, fn (int $x): int => match (true) {
        $x < 100 => 0xFF0000,
        $x < 190 => 0x0000FF,
        $x < 300 => 0x00FF00,
        default => 0xFFFF00,
    });
    $upscaled = geometryLoad($landscape)->resize(800, 300)->crop(200, 300, CropPosition::Top);
    $notUpscaled = geometryLoad($landscape)->crop(100, 150, CropPosition::Top);
    foreach ([[$upscaled, 200, 300], [$notUpscaled, 100, 150]] as [$image, $width, $height]) {
        expect(geometrySize($image))->toBe([$width, $height])
            ->and(imagecolorat($image->image(), 10, 10))->toBe(0x0000FF)
            ->and(imagecolorat($image->image(), $width - 11, $height - 11))->toBe(0x00FF00);
    }

    $portrait = "$this->geometryDirectory/portrait.png";
    geometryFixture($portrait, 400, 900, fn (int $x, int $y): int => match (true) {
        $y < 100 => 0xFF0000,
        $y < 600 => 0x00FF00,
        default => 0xFFFF00,
    });
    $top = geometryLoad($portrait)->resize(200, 450)->crop(200, 300, CropPosition::Top);
    $bottom = geometryLoad($portrait)->resize(200, 450)->crop(200, 300, CropPosition::Bottom);
    expect(geometrySize($top))->toBe([200, 300])
        ->and(imagecolorat($top->image(), 100, 10))->toBe(0xFF0000)
        ->and(imagecolorat($top->image(), 100, 290))->toBe(0x00FF00)
        ->and(imagecolorat($bottom->image(), 100, 290))->toBe(0xFFFF00);
});

it('keeps positive dimensions and distinguishes padding from enlargement', function (): void {
    $small = "$this->geometryDirectory/small.png";
    geometryFixture($small, 2, 1, fn (): int => 0x660099);

    expect(geometrySize(geometryLoad($small)->width(7, [Constraint::PreserveAspectRatio, Constraint::DoNotUpsize])))->toBe([2, 1])
        ->and(geometrySize(geometryLoad($small)->width(7)))->toBe([7, 4])
        ->and(geometrySize(geometryLoad($small)->height(3)))->toBe([6, 3])
        ->and(geometrySize(geometryLoad($small)->width(1)))->toBe([1, 1])
        ->and(geometrySize(geometryLoad($small)->fit(Fit::Max, 5, 5)))->toBe([2, 1])
        ->and(geometrySize(geometryLoad($small)->fit(Fit::Contain, 5, 5)))->toBe([5, 3])
        ->and(geometrySize(geometryLoad($small)->fit(Fit::Stretch, 5, 5)))->toBe([5, 5]);

    $padded = geometryLoad($small)->resizeCanvas(5, 4, AlignPosition::BottomRight, backgroundColor: '#ffffff');
    expect(geometrySize($padded))->toBe([5, 4])
        ->and(imagecolorat($padded->image(), 2, 3))->toBe(0xFFFFFF)
        ->and(imagecolorat($padded->image(), 3, 3))->toBe(0x660099);

    $odd = geometryLoad($this->grid)->manualCrop(3, 3, 0, 0)->resizeCanvas(6, 6, AlignPosition::Center, backgroundColor: '#ffffff');
    expect(imagecolorat($odd->image(), 1, 1))->toBe(0xFFFFFF)
        ->and(imagecolorat($odd->image(), 2, 2))->toBe(0x101080);
});

it('rotates and flips before the manual crop and subsequent resize', function (): void {
    $image = geometryLoad($this->grid)->orientation(Orientation::Rotate90)->flip(FlipDirection::Horizontal);
    expect(geometrySize($image))->toBe([5, 7])
        ->and(imagecolorat($image->image(), 0, 0))->toBe(0x101080);

    $image->manualCrop(2, 2, 1, 2)->resize(4, 4);
    expect(geometrySize($image))->toBe([4, 4])
        ->and(imagecolorat($image->image(), 0, 0))->toBe(0x302080)
        ->and(imagecolorat($image->image(), 3, 3))->toBe(0x403080);

    $different = geometryLoad($this->grid)->flip(FlipDirection::Horizontal)->orientation(Orientation::Rotate90)->manualCrop(2, 2, 1, 2)->resize(4, 4);
    expect(imagecolorat($different->image(), 0, 0))->toBe(0x504080);

    $clipped = geometryLoad($this->grid)->manualCrop(3, 3, 6, 4);
    expect(geometrySize($clipped))->toBe([1, 1]);
    expect(imagecolorat(geometryLoad($this->grid)->orientation(Orientation::Rotate180)->image(), 0, 0))->toBe(0x705080)
        ->and(imagecolorat(geometryLoad($this->grid)->orientation(Orientation::Rotate270)->image(), 0, 0))->toBe(0x701080)
        ->and(imagecolorat(geometryLoad($this->grid)->flip(FlipDirection::Vertical)->image(), 0, 0))->toBe(0x105080);
});

it('orients EXIF JPEGs on load before crop and does not apply the tag again on reload', function (ImageDriver $driver): void {
    if (! gd_info()['JPEG Support'] || ! extension_loaded('exif') || ($driver === ImageDriver::Imagick && ! extension_loaded('imagick'))) {
        $this->markTestSkipped('The chosen driver, JPEG support and EXIF are required.');
    }

    $source = "$this->geometryDirectory/quadrants.png";
    $jpeg = "$this->geometryDirectory/oriented.jpg";
    $output = "$this->geometryDirectory/oriented-output.jpg";
    geometryFixture($source, 48, 32, fn (int $x, int $y): int => match (true) {
        $x < 24 && $y < 16 => 0xFF0000,
        $x >= 24 && $y < 16 => 0x00FF00,
        $x < 24 => 0x0000FF,
        default => 0xFFFF00,
    });
    imagejpeg(imagecreatefrompng($source), $jpeg, 100);
    $encoded = file_get_contents($jpeg);
    // One little-endian IFD0 entry: Orientation (SHORT, count 1).
    $exif = "Exif\0\0II".pack('vVvvvVv', 42, 8, 1, 0x0112, 3, 1, 6)."\0\0".pack('V', 0);
    file_put_contents($jpeg, substr($encoded, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($encoded, 2));

    expect(exif_read_data($jpeg)['Orientation'])->toBe(6)->and(array_slice(getimagesize($jpeg), 0, 2))->toBe([48, 32]);
    $image = geometryLoad($jpeg, $driver);
    expect(geometrySize($image))->toBe([32, 48]);

    $image->manualCrop(16, 20, 0, 0)->quality(95)->save($output);
    expect(geometrySize(geometryLoad($output, $driver)))->toBe([16, 20]);
    $cropped = imagecreatefromjpeg($output);
    $pixel = imagecolorsforindex($cropped, imagecolorat($cropped, 7, 7));
    expect($pixel['blue'])->toBeGreaterThan(240)->and($pixel['red'])->toBeLessThan(12)->and($pixel['green'])->toBeLessThan(12);
})->with([ImageDriver::Gd, ImageDriver::Imagick]);

it('applies the correction and effects in order, then applies the background and logo', function (): void {
    $asset = "$this->geometryDirectory/alpha.png";
    geometryFixture($asset, 7, 5, fn (int $x, int $y): int => $x < 2 ? 0x7F000000 : (0x003344 | ($x * 25 + $y * 14) << 16));
    $logo = "$this->geometryDirectory/logo.png";
    geometryFixture($logo, 2, 1, fn (): int => 0x29B866);

    $effects = fn (Image $image): Image => $image->gamma(1.4)->colorize(4, -3, 8)
        ->greyscale()->sepia()->blur(1)->sharpen(20)->pixelate(2);
    $ordered = $effects(geometryLoad($asset)->brightness(12)->contrast(18))->background('#05111f')->watermark($logo);
    $reversed = $effects(geometryLoad($asset)->contrast(18)->brightness(12))->background('#05111f')->watermark($logo);

    expect(geometrySize($ordered))->toBe([7, 5])
        ->and(imagecolorat($ordered->image(), 0, 0))->toBe(0x05111F)
        ->and(imagecolorat($ordered->image(), 6, 4))->toBe(0x29B866)
        ->and(imagecolorat($ordered->image(), 4, 1))->toBe(0xE3BF95)
        ->and(imagecolorat($reversed->image(), 4, 1))->toBe(0xD2AE84);

    $afterEffects = $effects(geometryLoad($this->grid))->watermark($logo);
    $beforeEffects = $effects(geometryLoad($this->grid)->watermark($logo));
    expect(imagecolorat($afterEffects->image(), 6, 4))->toBe(0x29B866)
        ->and(imagecolorat($beforeEffects->image(), 6, 4))->not->toBe(0x29B866);
});

it('compares GD overlay with exact internal border strips', function (): void {
    $image = geometryLoad($this->grid)->border(1, BorderType::Overlay, '#ffffff');
    expect(geometrySize($image))->toBe([7, 5])
        ->and(imagecolorat($image->image(), 0, 0))->toBe(0x101080)
        ->and(imagecolorat($image->image(), 1, 1))->toBe(0xFFFFFF)
        ->and(imagecolorat($image->image(), 6, 4))->toBe(0x705080);

    $bordered = geometryLoad($this->grid);
    $horizontal = (new GdDriver)->new(7, 1, '#ffffff');
    $vertical = (new GdDriver)->new(1, 3, '#ffffff');
    $bordered->insert($horizontal, AlignPosition::TopLeft)->insert($horizontal, AlignPosition::TopLeft, 0, 4)
        ->insert($vertical, AlignPosition::TopLeft, 0, 1)->insert($vertical, AlignPosition::TopLeft, 6, 1);
    expect(geometrySize($bordered))->toBe([7, 5])
        ->and(imagecolorat($bordered->image(), 0, 0))->toBe(0xFFFFFF)
        ->and(imagecolorat($bordered->image(), 6, 4))->toBe(0xFFFFFF)
        ->and(imagecolorat($bordered->image(), 1, 1))->toBe(0x202080);
});

it('encodes JPEG and WebP with distinct lossy quality, and lossless PNG with distinct compression', function (ImageDriver $driver): void {
    if (! gd_info()['JPEG Support'] || ! gd_info()['WebP Support'] || ($driver === ImageDriver::Imagick && ! extension_loaded('imagick'))) {
        $this->markTestSkipped('The chosen driver and JPEG/WebP support are required.');
    }

    $source = "$this->geometryDirectory/detail.png";
    geometryFixture($source, 64, 48, fn (int $x, int $y): int => (($x * 17 + $y * 5) & 255) << 16 | (($x * 9 + $y * 19) & 255) << 8 | (($x * 21 + $y * 3) & 255));
    foreach (['jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP, 'png' => IMAGETYPE_PNG] as $extension => $type) {
        $low = "$this->geometryDirectory/low.$extension";
        $high = "$this->geometryDirectory/high.$extension";
        geometryLoad($source, $driver)->quality(15)->save($low);
        geometryLoad($source, $driver)->quality(95)->save($high);
        expect(array_slice(getimagesize($low), 0, 3))->toBe([64, 48, $type])
            ->and(array_slice(getimagesize($high), 0, 3))->toBe([64, 48, $type]);

        $lowPixels = imagecreatefromstring(file_get_contents($low));
        $highPixels = imagecreatefromstring(file_get_contents($high));
        $sampleLow = imagecolorat($lowPixels, 13, 17);
        $sampleHigh = imagecolorat($highPixels, 13, 17);
        if ($extension === 'png') {
            expect($sampleLow)->toBe(0x32B844)->and($sampleHigh)->toBe($sampleLow);
        } else {
            expect($sampleLow)->not->toBe($sampleHigh);
        }
    }

    if ($driver === ImageDriver::Gd) {
        expect(file_get_contents($low))->not->toBe(file_get_contents($high))
            ->and(fn () => geometryLoad($source)->quality(0)->save("$this->geometryDirectory/zero.png"))->toThrow('imagepng():');
    }
})->with([ImageDriver::Gd, ImageDriver::Imagick]);

it('preserves transparency in PNG and WebP and flattens it explicitly for JPEG', function (): void {
    if (! gd_info()['JPEG Support'] || ! gd_info()['WebP Support']) {
        $this->markTestSkipped('GD JPEG and WebP codecs are required.');
    }

    $source = "$this->geometryDirectory/transparent.png";
    geometryFixture($source, 32, 16, fn (int $x): int => $x < 16 ? 0x7F000000 : 0x0080FF);
    foreach (['png', 'webp', 'jpeg'] as $format) {
        $output = "$this->geometryDirectory/encoded.$format";
        $image = geometryLoad($source);
        if ($format === 'jpeg') {
            $image->background('#ffffff')->quality(95);
        } elseif ($format === 'webp') {
            $image->quality(100);
        }
        $image->save($output);

        $decoded = imagecreatefromstring(file_get_contents($output));
        $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 7, 7));
        if ($format === 'jpeg') {
            expect($pixel)->toBe(['red' => 255, 'green' => 255, 'blue' => 255, 'alpha' => 0]);
        } else {
            expect($pixel['alpha'])->toBe(127)->and(imagecolorat($decoded, 23, 7))->toBe(0x0080FF);
        }
    }
});

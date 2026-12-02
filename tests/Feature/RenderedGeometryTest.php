<?php

use ApiMedia\Thumbnails\Enums\Axis;
use ApiMedia\Thumbnails\Enums\Format;
use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Enums\Rotation;
use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;
use ApiMedia\Thumbnails\ValueObjects\Focus;

beforeEach(function (): void {
    $this->gridSource = tempnam(sys_get_temp_dir(), 'geometry-grid-');
    $grid = imagecreatetruecolor(7, 5);
    for ($y = 0; $y < 5; $y++) {
        for ($x = 0; $x < 7; $x++) {
            imagesetpixel($grid, $x, $y, (($x + 1) * 16 << 16) | (($y + 1) * 16 << 8) | 0x80);
        }
    }
    imagepng($grid, $this->gridSource);
});

afterEach(function (): void {
    unlink($this->gridSource);
});

it('crops all nine anchors and accepts a fractional focus through both recipe forms', function (): void {
    $origins = [
        'top-left' => [0x101080, 0x101080],
        'top' => [0x301080, 0x101080],
        'top-right' => [0x501080, 0x101080],
        'left' => [0x101080, 0x102080],
        'center' => [0x301080, 0x102080],
        'right' => [0x501080, 0x102080],
        'bottom-left' => [0x101080, 0x104080],
        'bottom' => [0x301080, 0x104080],
        'bottom-right' => [0x501080, 0x104080],
    ];
    $original = thumb($this->gridSource)->format(Format::Png);
    foreach ($origins as $anchor => [$horizontal, $vertical]) {
        foreach ([[3, 5, $horizontal], [7, 2, $vertical]] as [$w, $h, $expected]) {
            $bytes = $original->cover($w, $h, Position::from($anchor))->bytes();
            expect($bytes)->toBeString()
                ->and(thumb($this->gridSource, "w=$w&h=$h&fit=cover&pos=$anchor&format=png")->bytes())->toBe($bytes);
            $image = imagecreatefromstring($bytes);
            expect([imagesx($image), imagesy($image)])->toBe([$w, $h])
                ->and(imagecolorat($image, 0, 0))->toBe($expected);
        }
    }

    $fractional = $original->cover(3, 5, Focus::at(49.9, 50))->bytes();
    expect($fractional)->toBeString()
        ->and(thumb($this->gridSource, 'w=3&h=5&fit=cover&focus=49.9,50&format=png')->bytes())->toBe($fractional)
        ->and(imagecolorat(imagecreatefromstring($fractional), 0, 0))->toBe(0x201080)
        ->and(imagecolorat(imagecreatefromstring($original->cover(3, 5)->bytes()), 0, 0))->toBe(0x301080)
        ->and(imagecolorat(imagecreatefromstring($original->cover(3, 5, Focus::at(100, 50))->bytes()), 0, 0))->toBe(0x501080);
});

it('sizes independent branches of a small source and retains the documented padding alignment', function (): void {
    $base = thumb($this->gridSource)->format(Format::Png)->crop(0, 0, 2, 1);
    $original = $base->bytes();
    foreach ([
        [$base->width(7), 'w=7', [2, 1]],
        [$base->width(7, upscale: true), 'w=7&upscale=1', [7, 4]],
        [$base->height(3, upscale: true), 'h=3&upscale=1', [6, 3]],
        [$base->width(1), 'w=1', [1, 1]],
        [$base->contain(5, 5), 'w=5&h=5', [2, 1]],
        [$base->contain(5, 5, upscale: true), 'fit=contain&w=5&h=5&upscale=1', [5, 3]],
        [$base->stretch(5, 5), 'fit=stretch&w=5&h=5', [5, 5]],
        [$base->cover(5, 5), 'fit=cover&w=5&h=5', [1, 1]],
    ] as [$branch, $query, $size]) {
        $bytes = $branch->bytes();
        expect($bytes)->toBeString()
            ->and(thumb($this->gridSource, 'format=png&crop=0,0,2,1&'.$query)->bytes())->toBe($bytes)
            ->and(array_slice(getimagesizefromstring($bytes), 0, 2))->toBe($size);
    }
    expect($base->bytes())->toBe($original);

    $padded = $base->pad(5, 4, '#aabbcc', Position::BottomRight)->bytes();
    expect($padded)->toBe(thumb($this->gridSource, 'w=5&h=4&fit=pad&pad-bg=%23aabbcc&pos=bottom-right&crop=0,0,2,1&format=png')->bytes());
    $image = imagecreatefromstring($padded);
    expect([imagesx($image), imagesy($image)])->toBe([5, 4])
        ->and(imagecolorat($image, 2, 3))->toBe(0xAABBCC)
        ->and(imagecolorat($image, 3, 3))->toBe(0x101080);

    $odd = imagecreatefromstring(thumb($this->gridSource)->format(Format::Png)->crop(0, 0, 3, 3)->pad(6, 6)->bytes());
    expect(imagecolorat($odd, 1, 1))->toBe(0xFFFFFF)->and(imagecolorat($odd, 2, 2))->toBe(0x101080);
});

it('rotates and reflects before validating the crop and resizing it', function (): void {
    $base = thumb($this->gridSource)->format(Format::Png);
    $bytes = $base->rotate(Rotation::Clockwise90)->flip(Axis::Horizontal)->crop(1, 2, 2, 2)->stretch(4, 4)->bytes();
    expect($bytes)->toBeString()
        ->and(thumb($this->gridSource, 'fit=stretch&w=4&h=4&crop=1,2,2,2&flip=horizontal&rotate=90&format=png')->bytes())->toBe($bytes);
    $image = imagecreatefromstring($bytes);
    expect([imagesx($image), imagesy($image)])->toBe([4, 4])
        ->and(imagecolorat($image, 0, 0))->toBe(0x302080)
        ->and(imagecolorat($image, 3, 3))->toBe(0x403080)
        ->and(imagecolorat(imagecreatefromstring($base->rotate(Rotation::HalfTurn)->bytes()), 0, 0))->toBe(0x705080)
        ->and(imagecolorat(imagecreatefromstring($base->rotate(Rotation::Counterclockwise90)->bytes()), 0, 0))->toBe(0x701080)
        ->and(imagecolorat(imagecreatefromstring($base->flip(Axis::Vertical)->bytes()), 0, 0))->toBe(0x105080);
    expect(fn () => $base->crop(6, 4, 3, 3)->bytes())->toThrow(InvalidRecipe::class, 'outside the oriented image');
});

it('applies EXIF before the recipe and emits no orientation tag for later viewers', function (): void {
    $jpeg = imagecreatetruecolor(48, 32);
    imagefilledrectangle($jpeg, 0, 0, 47, 15, 0xFF0000);
    imagefilledrectangle($jpeg, 0, 16, 47, 31, 0x0000FF);
    imagejpeg($jpeg, $this->gridSource, 100);
    $encoded = file_get_contents($this->gridSource);
    // EXIF IFD0 Orientation (SHORT, count 1) = 6, clockwise.
    $exif = "Exif\0\0II".pack('vVvvvVv', 42, 8, 1, 0x0112, 3, 1, 6)."\0\0".pack('V', 0);
    file_put_contents($this->gridSource, substr($encoded, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($encoded, 2));

    expect(array_slice(getimagesizefromstring(thumb($this->gridSource)->bytes()), 0, 2))->toBe([32, 48]);
    $cropped = thumb($this->gridSource)->crop(0, 0, 16, 20)->format(Format::Jpeg)->quality(95)->bytes();
    expect($cropped)->toBeString()->and(array_slice(getimagesizefromstring($cropped), 0, 2))->toBe([16, 20]);
    $image = imagecreatefromstring($cropped);
    $pixel = imagecolorsforindex($image, imagecolorat($image, 7, 7));
    expect($pixel['blue'])->toBeGreaterThan(240)->and($pixel['red'])->toBeLessThan(12);
    file_put_contents($this->gridSource, $cropped);
    expect(array_slice(getimagesizefromstring(thumb($this->gridSource)->bytes()), 0, 2))->toBe([16, 20]);
});

it('rejects a cover whose resized intermediate exceeds the working surface limit', function (): void {
    expect(fn () => thumb($this->gridSource)->cover(8192, 8192, upscale: true)->bytes())
        ->toThrow(InvalidRecipe::class, 'Result exceeds the size limit');
});

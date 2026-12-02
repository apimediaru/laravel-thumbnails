<?php

use ApiMedia\Thumbnails\Enums\Format;
use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Exceptions\MissingSource;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Spatie\Image\Exceptions\CouldNotLoadImage;

it('encodes the same top portrait through both recipes', function (int $height, array $samples): void {
    $source = tempnam(sys_get_temp_dir(), 'portrait');
    try {
        PortraitFixture::write($source, $height);
        Storage::shouldReceive('disk')->never();
        $calls = 0;
        $request = thumb($source)->placeholder(function () use (&$calls) {
            $calls++;

            return '/missing';
        });
        expect(thumb(null)->bytes())->toBeNull();
        $bytes = $request->cover(200, 300, Position::Top, upscale: true)->bytes();
        expect($bytes)->toBeString()
            ->and(thumb($source, 'h=300&w=200&zc=T&aoe=1')->bytes())->toBe($bytes)
            ->and(thumb($source, 'fit=cover&upscale=1&w=200&pos=top&h=300')->bytes())->toBe($bytes);
        [$w, $h, $type] = getimagesizefromstring($bytes);
        expect([$w, $h, $type])->toBe([200, 300, IMAGETYPE_WEBP]);
        $decoded = imagecreatefromstring($bytes);
        foreach ($samples as [$x, $y, $expected]) {
            $rgb = imagecolorat($decoded, $x, $y);
            foreach ([0, 8, 16] as $shift) {
                expect(abs((($rgb >> $shift) & 255) - (($expected >> $shift) & 255)))->toBeLessThan(12);
            }
        }
        expect($request->format(Format::Png)->bytes())->not->toBe($bytes)
            ->and(thumb(null)->bytes())->toBeNull()->and($calls)->toBe(0);
    } finally {
        unlink($source);
    }
})->with([
    'landscape cropped on both sides' => [150, [[10, 30, 0xFF0000], [100, 140, 0x00FF00], [190, 280, 0x0000FF]]],
    'tall original cropped at the bottom' => [900, [[10, 35, 0], [100, 35, 0xFF0000], [100, 275, 0x00FF00]]],
]);

it('reports a missing or corrupt original and uses the placeholder only for URL output', function (bool $missing): void {
    Exceptions::fake();
    $source = tempnam(sys_get_temp_dir(), 'unavailable');
    try {
        if ($missing) {
            unlink($source);
        } else {
            file_put_contents($source, 'invalid image bytes');
        }
        $calls = 0;
        $request = thumb($source)->placeholder(function () use (&$calls) {
            $calls++;

            return '/fallback.svg';
        });
        expect($request->bytes())->toBeNull()->and($calls)->toBe(0)
            ->and($request->url())->toBe('/fallback.svg')->and($calls)->toBe(1)
            ->and($request->placeholder(null)->url())->toBeNull()
            ->and(Blade::render('<img src="{{ $request }}">', compact('request')))
            ->toBe('<img src="/fallback.svg">');
        Exceptions::assertReported($missing ? MissingSource::class : CouldNotLoadImage::class);
    } finally {
        if (file_exists($source)) {
            unlink($source);
        }
    }
})->with([true, false]);

it('rejects invalid recipes on a real source without treating them as missing covers', function (string $query): void {
    $source = tempnam(sys_get_temp_dir(), 'bad-recipe');
    try {
        PortraitFixture::write($source, 150);
        expect(fn () => thumb($source, $query, placeholder: '/missing')->bytes())
            ->toThrow(InvalidArgumentException::class);
    } finally {
        unlink($source);
    }
})->with([
    'unknown option' => 'bad-option=1',
    'negative dimension' => 'w=-1',
    'duplicate option' => 'w=200&w=300',
    'alias duplicates its canonical field' => 'w=200&h=300&zc=T&pos=bottom',
    'multiple fits' => 'w=200&h=300&fit=contain&fit=cover',
    'structured input for a scalar' => 'w[]=200',
]);

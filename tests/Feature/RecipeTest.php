<?php

use ApiMedia\Thumbnails\Exceptions\InvalidRecipe;
use ApiMedia\Thumbnails\Rendering\Recipe;

it('canonicalizes aliases, scalar types, focus anchors and neutral operations before hashing', function (): void {
    $expected = ['fit' => 'cover', 'focus' => [50.0, 0.0], 'format' => 'webp', 'h' => 3, 'quality' => 80, 'w' => 2];
    foreach ([
        'w=02&h=3&zc=T&aoe=0',
        'h=3&w=2&fit=cover&focus=50.00,0&brightness=0&pixelate=1&border=0,ffffff',
        'fit=cover&pos=top&w=2&h=3&format=webp&quality=80&contrast=0.5&gamma=1&colorize=0,0,0',
    ] as $query) {
        expect(Recipe::normalize($query))->toBe($expected);
    }
    expect(json_encode(Recipe::normalize('w=3&h=4&fit=cover&focus=-0,-0')))
        ->toBe(json_encode(Recipe::normalize('w=3&h=4&zc=TL')));
    expect(Recipe::normalize('contrast=18.5'))->toBe(Recipe::normalize('contrast=18'))
        ->and(Recipe::normalize('contrast=-18.5'))->toBe(Recipe::normalize('contrast=-18'));
});

it('applies format and quality defaults independently', function (): void {
    config(['thumbnails.quality' => 71]);
    expect(Recipe::normalize('f=jpg'))->toBe(['background' => '#ffffff', 'format' => 'jpeg', 'quality' => 71])
        ->and(Recipe::normalize('q=80'))->toBe(['format' => 'webp', 'quality' => 80])
        ->and(Recipe::normalize('format=png'))->toBe(['format' => 'png']);
    config(['thumbnails.format' => 'png', 'thumbnails.quality' => 11]);
    expect(Recipe::normalize(null))->toBe(['format' => 'png'])
        ->and(fn () => Recipe::normalize('quality=11'))->toThrow(InvalidRecipe::class);
});

it('checks expanded option names before applying user defaults', function (): void {
    $allowed = ['w', 'h', 'fit'];
    expect(Recipe::normalize('w=3&h=2&fit=cover', allowed: $allowed)['focus'])->toBe([50.0, 50.0])
        ->and(fn () => Recipe::normalize('w=3&h=2&zc=T', allowed: $allowed))->toThrow(InvalidRecipe::class)
        ->and(fn () => Recipe::normalize('w=3&h=2&zc=C', allowed: $allowed))->toThrow(InvalidRecipe::class);
});

it('rejects incompatible, ambiguous and out-of-range options', function (string $query): void {
    expect(fn () => Recipe::normalize($query))->toThrow(InvalidRecipe::class);
})->with([
    'w=0', 'w=8193', 'h=1.5', 'q=101', 'q=-1', 'background=red', 'focus=101,0',
    'crop=0,0,1', 'colorize=0,0,101', 'gamma=NaN', 'blur=1e2', 'w=2&upscale=1&aoe=1',
    'f=jpg&format=jpeg', 'pos=left', 'w=1&fit=pad', 'watermark-pos=top', 'pad-bg=000000',
    'w=1&h=2&fit=stretch&upscale=1', 'w=1&h=2&fit=cover&pos=center&focus=50,50',
]);

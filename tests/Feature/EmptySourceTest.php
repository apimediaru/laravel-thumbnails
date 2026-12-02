<?php

use ApiMedia\Thumbnails\Enums\Axis;
use ApiMedia\Thumbnails\Enums\Format;
use ApiMedia\Thumbnails\Enums\Position;
use ApiMedia\Thumbnails\Enums\Rotation;
use ApiMedia\Thumbnails\ThumbnailRequest;
use ApiMedia\Thumbnails\Thumbnails;
use ApiMedia\Thumbnails\ValueObjects\Focus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Models\Article;

it('exercises every public request operation on the empty model relation without I/O', function (): void {
    $source = (new Article)->cover?->path;
    Storage::shouldReceive('disk')->never();
    Cache::shouldReceive('store', 'lock', 'get', 'put')->never();
    Queue::shouldReceive('push')->never();
    Exceptions::fake();
    DB::listen(fn () => throw new RuntimeException('Unexpected SQL'));

    $request = thumb($source, 'bad-option=1', disk: 'missing');
    $examples = [
        'width' => [-1, true],
        'cover' => [-1, 0, Focus::at(10, 90), true],
        'height' => [-10],
        'contain' => [0, -1],
        'pad' => [0, -1, 'invalid', Position::Left, true],
        'stretch' => [0, 0],
        'crop' => [-5, -4, -3, -2],
        'rotate' => [Rotation::Clockwise90],
        'flip' => [Axis::Horizontal],
        'brightness' => [-200],
        'contrast' => [-2.5],
        'gamma' => [-1.0],
        'colorize' => [-100, 500, 300],
        'greyscale' => [],
        'sepia' => [],
        'blur' => [-1],
        'sharpen' => [-1.5],
        'pixelate' => [-1],
        'background' => ['invalid'],
        'border' => [-1, 'invalid'],
        'format' => [Format::Jpeg],
        'quality' => [-1],
        'watermark' => ['missing', Position::BottomRight],
        'placeholder' => [null],
    ];
    $methods = get_class_methods(ThumbnailRequest::class);
    expect($methods)->toEqualCanonicalizing(['__construct', ...array_keys($examples), 'url', 'bytes', '__toString']);
    foreach ($examples as $method => $args) {
        $request = $request->$method(...$args);
        expect($request->url())->toBeNull()->and($request->url(refresh: true))->toBeNull()
            ->and($request->bytes())->toBeNull()->and((string) $request)->toBe('');
    }
    expect($request->width(500)->width(-1)->watermark('unknown')->url(refresh: true))->toBeNull();
    Exceptions::assertNothingReported();
});

it('preserves omission and explicit null through both helpers and dependency injection', function (): void {
    config(['thumbnails.placeholder' => '/config']);
    $service = app(Thumbnails::class);
    foreach (['/config', '/provider', null] as $index => $expected) {
        if ($index > 0) {
            $service->setDefaultPlaceholder($expected);
        }
        foreach ([thumb(...), $service->for(...)] as $make) {
            $base = $make(null, 'bad-option=1', disk: 'missing');
            $local = $base->placeholder('/local');
            expect($make(null, placeholder: null)->url())->toBeNull()
                ->and($make(null, placeholder: '/explicit')->url())->toBe('/explicit')
                ->and($local->placeholder(null)->url())->toBeNull()
                ->and($local->url(refresh: true))->toBe('/local')
                ->and($local->bytes())->toBeNull()
                ->and((string) $local)->toBe('/local')
                ->and($base->url())->toBe($expected);
        }
        expect(thumb_url(null, 'bad-option=1', disk: 'missing'))->toBe($expected)
            ->and(thumb_url(null, placeholder: null))->toBeNull()
            ->and(thumb_url(null, placeholder: '/explicit'))->toBe('/explicit');
    }
});

it('only evaluates the chosen rule for URL output and reports its failure', function (): void {
    Exceptions::fake();
    $calls = 0;
    $failure = new RuntimeException('placeholder failed');
    app(Thumbnails::class)->setDefaultPlaceholder(function () use (&$calls, $failure) {
        $calls++;

        throw $failure;
    });
    $base = thumb(null);
    expect($base->bytes())->toBeNull()->and($base->placeholder(null)->url())->toBeNull()
        ->and($base->placeholder(fn () => null)->url())->toBeNull()
        ->and((string) $base->placeholder('/ok'))->toBe('/ok')->and($calls)->toBe(0);
    Exceptions::assertNothingReported();
    expect($base->url())->toBeNull()->and($calls)->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception === $failure);
});

it('evaluates a provider rule against the current HTTP request in the same application', function (): void {
    app(Thumbnails::class)->setDefaultPlaceholder(fn () => '/'.request()->getHost().'?a=1&b=2');
    foreach (['one.test', 'two.test'] as $host) {
        $this->get("http://$host/")->assertOk()->assertSee("src=\"/$host?a=1&amp;b=2\"", false);
    }
});

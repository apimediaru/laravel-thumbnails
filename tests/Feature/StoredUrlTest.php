<?php

use ApiMedia\Thumbnails\ImageRenderer;
use ApiMedia\Thumbnails\InvalidRecipe;
use ApiMedia\Thumbnails\Recipe;
use ApiMedia\Thumbnails\RenderLimits;
use ApiMedia\Thumbnails\SourceImage;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use ApiMedia\Thumbnails\ThumbnailStore;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Image\Exceptions\CouldNotLoadImage;

beforeEach(function (): void {
    $this->thumbnailState = storage_path('framework/testing/thumbnail-state-'.bin2hex(random_bytes(8)));
    config(['thumbnails.state_directory' => $this->thumbnailState]);
});

afterEach(function (): void {
    File::deleteDirectory($this->thumbnailState);
});

it('uses one configured public file for equivalent recipes and refreshes it atomically', function (): void {
    Exceptions::fake();
    $disk = Storage::fake('thumb-output', ['url' => 'https://images.test']);
    config(['thumbnails.disk' => 'thumb-output', 'thumbnails.directory' => 'cards']);
    $source = tempnam(sys_get_temp_dir(), 'stable-url');
    $other = tempnam(sys_get_temp_dir(), 'other-source');
    try {
        PortraitFixture::write($source, 150);
        copy($source, $other);
        $url = thumb_url($source, 'h=300&w=200&zc=T&aoe=1');
        expect($url)->toStartWith('https://images.test/cards/');
        $files = $disk->allFiles('cards');
        expect($files)->toHaveCount(1)->and($disk->url($files[0]))->toBe($url);
        $bytes = $disk->get($files[0]);
        expect(getimagesizefromstring($bytes)[0])->toBe(200)
            ->and(Blade::render('{{ thumb($source, "w=200&h=300&fit=cover&pos=top&upscale=1") }}', compact('source')))->toBe($url);
        $request = thumb($source, 'w=200&h=300&fit=cover&pos=top&upscale=1');
        expect($request->url(refresh: true))->toBe($url)
            ->and($disk->allFiles('cards'))->toBe($files)
            ->and(thumb_url($other, 'w=200&h=300&zc=T&aoe=1'))->not->toBe($url);
        file_put_contents($source, 'corrupt');
        expect($request->placeholder('/missing')->url(refresh: true))->toBe($url)
            ->and($disk->get($files[0]))->toBe($bytes)
            ->and($request->placeholder('/missing')->url())->toBe('/missing');
        Exceptions::assertReported(CouldNotLoadImage::class);
    } finally {
        unlink($source);
        unlink($other);
    }
});

it('fingerprints changed bytes and updates the fallback on a cache hit', function (): void {
    Exceptions::fake();
    $disk = Storage::fake('thumb-output');
    config(['thumbnails.disk' => 'thumb-output']);
    $renderer = new class extends ImageRenderer
    {
        public int $renders = 0;

        public function render(string $path, array $recipe, ?string $logo = null, ?RenderLimits $limits = null): string
        {
            $this->renders++;

            return parent::render($path, $recipe, $logo, $limits);
        }
    };
    app()->instance(ImageRenderer::class, $renderer);
    $source = tempnam(sys_get_temp_dir(), 'changed-source');
    try {
        $request = thumb($source, 'w=100')->placeholder('/missing');
        PortraitFixture::write($source, 150);
        touch($source, 1700000000);
        $first = $request->url();
        $original = file_get_contents($source);
        expect($request->url())->toBe($first)->and($renderer->renders)->toBe(1);

        PortraitFixture::write($source, 180);
        touch($source, 1700000000);
        expect($request->url())->not->toBe($first)->and($renderer->renders)->toBe(2)
            ->and($disk->allFiles())->toHaveCount(2);

        file_put_contents($source, $original);
        expect($request->url())->toBe($first)->and($renderer->renders)->toBe(2);

        unlink($source);
        expect($request->url())->toBe('/missing')->and($request->url(refresh: true))->toBe($first);
        config(['thumbnails.directory' => 'different-target']);
        expect($request->url(refresh: true))->toBe('/missing');
    } finally {
        if (is_file($source)) {
            unlink($source);
        }
    }
});

it('isolates private files and checks limits before accepting a hit or refresh', function (): void {
    Exceptions::fake();
    $public = Storage::fake('thumb-output');
    $private = Storage::fake('thumb-closed');
    config(['thumbnails.disk' => 'thumb-output', 'thumbnails.private_disk' => 'thumb-closed']);
    $source = tempnam(sys_get_temp_dir(), 'private-variant');
    try {
        PortraitFixture::write($source, 150);
        $image = SourceImage::from($source);
        $recipe = Recipe::normalize('w=200&format=png');
        $store = app(ThumbnailStore::class);
        $stored = $store->materialize($image, $recipe, private: true);

        $public->assertDirectoryEmpty('thumbnails');
        $files = $private->allFiles('thumbnails-private');
        expect($files)->toHaveCount(1)->and($private->getVisibility($files[0]))->toBe('private');
        expect($stored->contentType())->toBe('image/png')
            ->and($stored->bytes())->toBe($private->get($files[0]))
            ->and(fn () => $stored->url())->toThrow(LogicException::class);
        foreach ([false, true] as $refresh) {
            expect(fn () => $store->materialize($image, $recipe, refresh: $refresh, private: true, limits: new RenderLimits(100000, 100000, 100)))
                ->toThrow(InvalidRecipe::class);
        }

        file_put_contents($source, 'broken');
        expect(fn () => $store->materialize($image, $recipe, refresh: true, private: true, limits: new RenderLimits(100000, 100000, 200)))
            ->toThrow(CouldNotLoadImage::class);
        $fallback = $store->materialize($image, $recipe, refresh: true, private: true);
        expect($fallback->bytes())->toBe($stored->bytes())
            ->and(fn () => $fallback->url())->toThrow(LogicException::class)
            ->and(thumb_url($source, 'w=200&format=png'))->toBeNull();

        $private->delete($files[0]);
        expect(fn () => $store->materialize($image, $recipe, refresh: true, private: true))->toThrow(CouldNotLoadImage::class);
    } finally {
        unlink($source);
    }
});

it('rejects a private variant disk alias that points into a public root', function (): void {
    $public = Storage::fake('thumb-output');
    Storage::set('thumb-closed', Storage::build(['driver' => 'local', 'root' => $public->path('closed')]));
    config(['thumbnails.disk' => 'thumb-output', 'thumbnails.private_disk' => 'thumb-closed']);

    expect(fn () => app(ThumbnailStore::class)->materialize(SourceImage::from('/missing.png'), Recipe::normalize('w=100'), private: true))
        ->toThrow(RuntimeException::class, 'Private thumbnails must be outside public directories.');
    $public->assertDirectoryEmpty('/');
});

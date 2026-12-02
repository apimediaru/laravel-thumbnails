<?php

use ApiMedia\Thumbnails\Internal\Rendering\Recipe;
use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
use ApiMedia\Thumbnails\Internal\Storage\ThumbnailStore;
use ApiMedia\Thumbnails\Internal\Storage\VariantLimitExceeded;
use ApiMedia\Thumbnails\InvalidRecipe;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/thumbnail-quota-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->root.'/sources', recursive: true);
    $this->original = $this->root.'/sources/original.png';
    PortraitFixture::write($this->original, 150);
    chmod($this->original, 0644);
    $publicSource = ['driver' => 'local', 'root' => $this->root.'/sources', 'visibility' => 'public'];
    config([
        'filesystems.disks.quota-original' => $publicSource,
        'filesystems.disks.quota-alias' => ['root' => $this->root] + $publicSource,
        'filesystems.disks.quota-public' => ['driver' => 'local', 'root' => $this->root.'/public'],
        'filesystems.disks.quota-private' => ['driver' => 'local', 'root' => $this->root.'/private'],
        'thumbnails.disk' => 'quota-public',
        'thumbnails.private_disk' => 'quota-private',
        'thumbnails.state_directory' => $this->root.'/state',
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

it('shares a durable quota across aliases, access modes and original versions', function (): void {
    $source = SourceImage::from('original.png', 'quota-original');
    $store = app(ThumbnailStore::class);
    $recipe = Recipe::normalize('w=100&format=png');
    $url = $store->materialize($source, $recipe, maxVariants: 1)->url();
    $newStore = app(ThumbnailStore::class);
    expect($newStore->materialize($source, Recipe::normalize('f=png&w=0100'), maxVariants: 1)->url())->toBe($url);

    $alias = SourceImage::from('sources/original.png', 'quota-alias');
    expect(fn () => $newStore->materialize($alias, $recipe, maxVariants: 1))->toThrow(VariantLimitExceeded::class)
        ->and(fn () => $newStore->materialize($source, $recipe, private: true, maxVariants: 1))->toThrow(VariantLimitExceeded::class)
        ->and(fn () => $newStore->materialize(SourceImage::from($this->original), $recipe, maxVariants: 1))->toThrow(VariantLimitExceeded::class);

    PortraitFixture::write($this->original, 180);
    expect(fn () => $newStore->materialize($source, $recipe, maxVariants: 1))->toThrow(VariantLimitExceeded::class);
    $newUrl = $newStore->materialize($source, $recipe, maxVariants: 2)->url();
    expect($newUrl)->not->toBe($url)
        ->and(glob($this->root.'/public/thumbnails/*.png'))->toHaveCount(2);

    $other = $this->root.'/sources/another.png';
    copy($this->original, $other);
    expect($newStore->materialize(SourceImage::from($other), $recipe, maxVariants: 1)->url())->not->toBe($newUrl);
});

it('leaves trusted PHP hits available after filling the quota and bounds rejected state', function (): void {
    $source = SourceImage::from($this->original);
    $store = app(ThumbnailStore::class);
    $existing = Recipe::normalize('w=100&format=png');
    $existingUrl = $store->materialize($source, $existing)->url();
    $store->materialize($source, Recipe::normalize('w=101&format=png'), maxVariants: 1);
    expect($store->materialize($source, $existing, maxVariants: 1)->url())->toBe($existingUrl);

    foreach (range(102, 400) as $width) {
        expect(fn () => $store->materialize($source, Recipe::normalize("w=$width&format=png"), maxVariants: 1))
            ->toThrow(VariantLimitExceeded::class);
    }
    expect(count(glob($this->root.'/state/family-*.lock')))->toBeLessThanOrEqual(256)
        ->and(glob($this->root.'/state/original-*.lock'))->toHaveCount(1)
        ->and(glob($this->root.'/state/*/*.latest'))->toHaveCount(2)
        ->and(glob($this->root.'/public/thumbnails/*.png'))->toHaveCount(2);
});

it('reclaims a failed local publication and preserves quota after an interrupted commit', function (): void {
    $source = SourceImage::from($this->original);
    $store = app(ThumbnailStore::class);
    expect(fn () => $store->materialize($source, Recipe::normalize('crop=0,0,500,500'), maxVariants: 1))
        ->toThrow(InvalidRecipe::class);

    $blocked = $this->root.'/public/thumbnails';
    File::put($blocked, 'block directory creation');
    expect(fn () => $store->materialize($source, Recipe::normalize('w=101&format=png'), maxVariants: 1))
        ->toThrow(RuntimeException::class, 'Cannot create a thumbnail directory.');
    expect(glob($this->root.'/state/*.quota'))->toBe([]);
    File::delete($blocked);

    $store->materialize($source, Recipe::normalize('w=102&format=png'), maxVariants: 1);
    $journal = glob($this->root.'/state/*.quota')[0];
    $publishedEntry = array_key_first(json_decode(File::get($journal), true, flags: JSON_THROW_ON_ERROR));
    $publishedPath = glob($blocked.'/*.png')[0];
    File::put($journal, json_encode([$publishedEntry => $publishedPath, 'abandoned' => $blocked.'/absent.png'], JSON_THROW_ON_ERROR));

    expect(fn () => $store->materialize($source, Recipe::normalize('w=103&format=png'), maxVariants: 1))
        ->toThrow(VariantLimitExceeded::class);
    File::delete($publishedPath);
    expect(fn () => $store->materialize($source, Recipe::normalize('w=103&format=png'), maxVariants: 1))
        ->toThrow(VariantLimitExceeded::class);
    $store->materialize($source, Recipe::normalize('w=104&format=png'), maxVariants: 2);
    $entries = json_decode(File::get($journal), true, flags: JSON_THROW_ON_ERROR);
    expect($entries)->toHaveCount(2)->and($entries[$publishedEntry])->toBeTrue()
        ->and($entries)->not->toHaveKey('abandoned');
});

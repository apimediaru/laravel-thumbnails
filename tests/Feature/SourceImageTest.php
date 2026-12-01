<?php

use ApiMedia\Thumbnails\SourceImage;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

it('takes a single disk snapshot and removes it when the consumer finishes or fails', function (bool $fail): void {
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, 'original content');
    rewind($stream);
    $disk = Mockery::mock(FilesystemAdapter::class);
    Storage::shouldReceive('disk')->once()->with('remote')->andReturn($disk);
    $disk->shouldReceive('readStream')->once()->with('album/photo')->andReturn($stream);
    $source = SourceImage::from('album/./photo', 'remote');
    $tempPath = null;
    try {
        $source->snapshot(function (string $path, string $digest) use (&$tempPath, $fail): void {
            $tempPath = $path;
            expect(file_get_contents($path))->toBe('original content')
                ->and($digest)->toBe(hash('sha256', 'original content'));
            if ($fail) {
                throw new LogicException('failed consumer');
            }
        });
        expect($fail)->toBeFalse();
    } catch (LogicException $exception) {
        expect($fail)->toBeTrue()->and($exception->getMessage())->toBe('failed consumer');
    }
    expect($tempPath)->toBeString()->and(file_exists($tempPath))->toBeFalse()
        ->and(is_resource($stream))->toBeFalse();
})->with([false, true]);

it('distinguishes disks and paths while sharing equivalent disk paths', function (): void {
    $first = Storage::fake('first');
    $second = Storage::fake('second');
    Storage::fake('public');
    $source = tempnam(sys_get_temp_dir(), 'disk-images');
    try {
        PortraitFixture::write($source, 150);
        $bytes = file_get_contents($source);
        $first->put('album/a.png', $bytes, 'public');
        $first->put('album/b.png', $bytes, 'public');
        $second->put('album/a.png', $bytes, 'public');
        $url = thumb_url('album/a.png', 'w=100', disk: 'first');
        expect($url)->toBeString()
            ->and(thumb_url('album/./a.png', 'w=100', disk: 'first'))->toBe($url)
            ->and(thumb_url('album/b.png', 'w=100', disk: 'first'))->not->toBe($url)
            ->and(thumb_url('album/a.png', 'w=100', disk: 'second'))->not->toBe($url)
            ->and(thumb('album/a.png', disk: 'first')->width(100)->bytes())->toBe(thumb($source)->width(100)->bytes());
    } finally {
        unlink($source);
    }
});

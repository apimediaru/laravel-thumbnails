<?php

use ApiMedia\Thumbnails\Internal\Rendering\Recipe;
use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
use ApiMedia\Thumbnails\Internal\Storage\ThumbnailStore;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;

final class RevokeSourceAccessWhileReading extends php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            chmod($this->params, 0600);
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}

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

it('preserves POSIX path semantics and the family of a removed absolute source', function (): void {
    Exceptions::fake();
    Storage::fake('public');
    $root = sys_get_temp_dir().'/thumbnail-posix-'.bin2hex(random_bytes(6));
    mkdir($root.'/actual/leaf', 0700, true);
    mkdir($root.'/actual/literal');
    symlink($root.'/actual/leaf', $root.'/alias');
    try {
        PortraitFixture::write($root.'/a.png', 150);
        PortraitFixture::write($root.'/actual/a.png', 180);
        PortraitFixture::write($root.'/actual/literal\\name.png', 210);
        PortraitFixture::write($root.'/actual/literal/name.png', 240);
        $aliased = thumb($root.'/alias/../a.png', 'w=100')->placeholder('/missing');
        $aliasedImage = getimagesizefromstring($aliased->bytes());
        $literalImage = getimagesizefromstring(thumb($root.'/actual/literal\\name.png', 'w=100')->bytes());
        expect($aliasedImage[1])->toBe(45)->and($literalImage[1])->toBe(53)
            ->and(thumb($root.'/absent/../a.png', 'w=100')->bytes())->toBeNull();

        $url = $aliased->url();
        expect($url)->toStartWith('/storage/thumbnails/');
        unlink($root.'/actual/a.png');
        expect($aliased->url())->toBe('/missing')->and($aliased->url(refresh: true))->toBe($url);
    } finally {
        File::deleteDirectory($root);
    }
});

it('distinguishes disks and paths while sharing equivalent disk paths', function (): void {
    $first = Storage::fake('first', ['visibility' => 'public']);
    $second = Storage::fake('second', ['visibility' => 'public']);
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

it('requires an explicitly public local disk and its exact public file mode for a URL', function (): void {
    Exceptions::fake();
    $output = Storage::fake('public');
    Storage::fake('private-output');
    config(['thumbnails.private_disk' => 'private-output']);
    $default = Storage::fake('local');
    $catalog = Storage::fake('catalog', [
        'visibility' => 'public',
        'permissions' => ['file' => ['public' => 0664]],
    ]);
    try {
        PortraitFixture::write($default->path('source.png'), 150);
        $default->setVisibility('source.png', 'public');
        copy($default->path('source.png'), $catalog->path('source.png'));
        chmod($catalog->path('source.png'), 0640);
        $private = thumb('source.png', 'w=100', disk: 'local')->placeholder('/missing');
        $catalogRequest = thumb('source.png', 'w=100', disk: 'catalog')->placeholder('/missing');
        expect($default->getVisibility('source.png'))->toBe('public')
            ->and($catalog->getVisibility('source.png'))->toBe('public')
            ->and($private->url())->toBe('/missing')
            ->and($catalogRequest->url())->toBe('/missing');
        $default->setVisibility('source.png', 'private');
        expect($private->bytes())->toBeString()
            ->and(app(ThumbnailStore::class)->materialize(
                SourceImage::from('source.png', 'local'), Recipe::normalize('w=100'), private: true,
            )->bytes())->toBe($private->bytes());
        $output->assertDirectoryEmpty('/');

        $catalog->setVisibility('source.png', 'public');
        expect($catalogRequest->url())->toStartWith('/storage/thumbnails/');
    } finally {
        $default->delete('source.png');
        $catalog->delete('source.png');
    }
});

it('preserves a public URL on refresh only for verified absence or a readable source', function (): void {
    Exceptions::fake();
    $output = Storage::fake('public');
    $catalog = Storage::fake('catalog', ['visibility' => 'public']);
    $catalog->makeDirectory('album');
    $parent = $catalog->path('album');
    $source = $catalog->path('album/source.png');
    $outside = tempnam(sys_get_temp_dir(), 'outside-catalog');
    try {
        PortraitFixture::write($source, 150);
        PortraitFixture::write($outside, 180);
        chmod($source, 0644);
        chmod($outside, 0644);
        $request = thumb('album/source.png', 'w=100', disk: 'catalog')->placeholder('/missing');
        $url = $request->url();
        expect($url)->toStartWith('/storage/thumbnails/');

        chmod($source, 0600);
        expect($request->url(refresh: true))->toBe('/missing');
        chmod($source, 0644);
        chmod($parent, 0000);
        if (! is_executable($parent)) {
            expect($request->url(refresh: true))->toBe('/missing');
        }
        chmod($parent, 0755);

        unlink($source);
        expect($request->url(refresh: true))->toBe($url);
        $thumbnail = $output->path($output->allFiles()[0]);
        chmod($thumbnail, 0000);
        if (! is_readable($thumbnail)) {
            expect($request->url(refresh: true))->toBe('/missing');
        }
        chmod($thumbnail, 0644);
        symlink($outside, $source);
        expect($request->url(refresh: true))->toBe('/missing')
            ->and($output->allFiles())->toHaveCount(1);
    } finally {
        chmod($parent, 0755);
        if (is_file($source) || is_link($source)) {
            unlink($source);
        }
        unlink($outside);
    }
});

it('rejects a local source whose permission changes while opening or reading it', function (bool $duringRead): void {
    Exceptions::fake();
    $output = Storage::fake('public');
    $catalog = Storage::fake('catalog', ['visibility' => 'public']);
    $source = $catalog->path('source.png');
    try {
        PortraitFixture::write($source, 150);
        chmod($source, 0644);
        $request = thumb('source.png', 'w=100', disk: 'catalog')->placeholder('/missing');
        expect($request->url())->toStartWith('/storage/thumbnails/');

        if ($duringRead) {
            stream_filter_register('thumbnails.revoke-source-access', RevokeSourceAccessWhileReading::class);
        }
        Storage::set('catalog', new class($catalog, $duringRead) extends LocalFilesystemAdapter
        {
            public function __construct(LocalFilesystemAdapter $disk, private readonly bool $duringRead)
            {
                parent::__construct($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
            }

            public function readStream($path)
            {
                $file = $this->path($path);
                $stream = parent::readStream($path);
                if ($this->duringRead) {
                    stream_filter_append($stream, 'thumbnails.revoke-source-access', STREAM_FILTER_READ, $file);
                } else {
                    chmod($file, 0600);
                }

                return $stream;
            }
        });

        expect($request->url(refresh: true))->toBe('/missing')
            ->and(fileperms($source) & 0777)->toBe(0600)
            ->and($output->allFiles())->toHaveCount(1);
    } finally {
        unlink($source);
    }
})->with([false, true]);

it('reads remote bytes and restricts URLs to declared public source namespaces', function (): void {
    Exceptions::fake();
    $output = Storage::fake('public');
    $source = tempnam(sys_get_temp_dir(), 'remote-image');
    $readable = true;
    try {
        PortraitFixture::write($source, 150);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->allows('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
        $disk->shouldReceive('readStream')->with('photo.png')->times(3)
            ->andReturnUsing(function () use ($source, &$readable) {
                return $readable ? fopen($source, 'rb') : null;
            });
        Storage::set('remote', $disk);
        $request = thumb('photo.png', 'w=100', disk: 'remote')->placeholder('/missing');
        expect($request->url())->toBe('/missing')->and($request->bytes())->toBeString();
        $output->assertDirectoryEmpty('/');

        config(['thumbnails.public_source_disks' => ['remote']]);
        expect($request->url())->toStartWith('/storage/thumbnails/');
        $readable = false;
        expect($request->url(refresh: true))->toBe('/missing')
            ->and($output->allFiles())->toHaveCount(1);

        config(['thumbnails.public_source_disks' => []]);
        expect($request->url(refresh: true))->toBe('/missing');
    } finally {
        unlink($source);
    }
});

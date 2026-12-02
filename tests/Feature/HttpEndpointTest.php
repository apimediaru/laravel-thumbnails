<?php

namespace ApiMedia\Thumbnails\Tests\Feature;

use ApiMedia\Thumbnails\Internal\Rendering\ImageRenderer;
use ApiMedia\Thumbnails\Internal\Rendering\Recipe;
use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
use ApiMedia\Thumbnails\Internal\Storage\ThumbnailStore;
use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use ApiMedia\Thumbnails\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

final class HttpEndpointTest extends TestCase
{
    private bool $enabled = true;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('thumbnails.http.enabled', $this->enabled);
        $app['config']->set('thumbnails.http.public_paths', ['/storage' => 'public']);
        $app['config']->set('thumbnails.http.protected_paths', ['/album' => 'album']);
    }

    #[Test]
    public function the_route_is_opt_in(): void
    {
        $this->enabled = false;
        $this->refreshApplication();

        $this->assertFalse(Route::has('thumbnails.show'));
        $this->get('/thumbnails?src=/storage/photo.png&w=100')->assertNotFound();
    }

    #[Test]
    public function it_serves_the_same_materialized_variant_as_php(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        $public->makeDirectory('catalog');
        PortraitFixture::write($public->path('catalog/photo.png'), 150);
        $public->setVisibility('catalog/photo.png', 'public');

        $url = thumb_url('catalog/photo.png', 'w=100&format=png', disk: 'public');
        $this->assertNotNull($url);
        $response = $this->get('/thumbnails?src=/storage/catalog/photo.png&w=100&f=png');

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($public->get(substr($url, strlen('/storage/'))), $response->getContent());
        $this->assertCount(1, $public->allFiles('thumbnails'));
    }

    #[Test]
    public function public_requests_can_exclude_a_read_only_private_destination(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        PortraitFixture::write($public->path('source.png'), 150);
        $public->setVisibility('source.png', 'public');
        $local = Storage::fake('closed');
        Storage::set('closed', new FilesystemAdapter($local->getDriver(), $local->getAdapter(), [
            'root' => $local->path(''), 'read-only' => true,
        ]));
        config(['thumbnails.private_disk' => 'closed']);

        $this->get('/thumbnails?src=/storage/source.png&w=40')->assertOk();
    }

    #[Test]
    public function encoded_site_paths_from_nuxt_resolve_to_the_same_source(): void
    {
        $disk = Storage::fake('public', ['visibility' => 'public']);
        $disk->makeDirectory('catalog');
        $name = 'café bleu.png';
        PortraitFixture::write($disk->path('catalog/'.$name), 150);
        $disk->setVisibility('catalog/'.$name, 'public');
        $uris = ['/storage/catalog/'.$name, '/storage/catalog/'.rawurlencode($name)];
        foreach ($uris as $uri) {
            $response = $this->get('/thumbnails?'.http_build_query(['src' => $uri, 'w' => 80]));
            $response->assertOk()->assertHeader('Content-Type', 'image/webp');
        }
        $this->assertCount(1, $disk->allFiles('thumbnails'));
    }

    #[Test]
    public function protected_paths_authorize_every_request_and_store_only_private_variants(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        $output = Storage::fake('local');
        $album = Storage::fake('album');
        PortraitFixture::write($album->path('photo.png'), 150);
        config(['thumbnails.http.protected_paths' => ['/storage/album' => 'album']]);

        $uri = '/thumbnails?src=/storage/album/photo.png&w=100';
        $granted = true;
        $checks = 0;
        Gate::define('thumbnails.view', static function (GenericUser $user, string $path, string $disk) use (&$granted, &$checks): bool {
            $checks++;

            return $granted && $user->getAuthIdentifier() === 42 && in_array($path, ['photo.png', 'link.png'], true) && $disk === 'album';
        });
        $this->get($uri)->assertNotFound();
        $output->assertDirectoryEmpty('thumbnails-private');

        $this->actingAs(new GenericUser(['id' => 42]));
        $first = $this->get($uri)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('private', $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
        $renderer = $this->createPartialMock(ImageRenderer::class, ['render']);
        $renderer->method('render')->willThrowException(new \RuntimeException('Temporary encoder failure.'));
        $previous = (new ThumbnailStore($renderer))->materialize(
            SourceImage::from('photo.png', 'album'), Recipe::normalize('w=100'), refresh: true, private: true,
        );
        $this->assertSame($first->getContent(), $previous->bytes());
        expect(fn () => $previous->url())->toThrow(\LogicException::class);

        $second = $this->get($uri)->assertOk();
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertTrue(symlink($album->path('photo.png'), $album->path('link.png')));
        $this->get('/thumbnails?src=/storage/album/link.png&w=100')->assertNotFound();
        $granted = false;
        $this->get($uri)->assertNotFound();
        $this->assertSame(4, $checks);
        $this->assertCount(1, $output->allFiles('thumbnails-private'));
        $public->assertDirectoryEmpty('thumbnails');
    }

    #[Test]
    public function invalid_queries_fail_even_if_the_requested_variant_is_cached(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        PortraitFixture::write($public->path('photo.png'), 150);
        $public->setVisibility('photo.png', 'public');
        $this->get('/thumbnails?src=/storage/photo.png&w=100&h=100&fit=cover')->assertOk();

        config(['thumbnails.http.allowed' => ['w', 'h', 'fit', 'format', 'disk', 'path', 'refresh', 'mode', 'storage', 'private', 'placeholder']]);
        foreach ([
            'src=/storage/photo.png&w=100&h=100&zc=T',
            'src=/storage/photo.png&w=100&%77=100',
            'src=/storage/photo.png&w[]=100',
            'src=/storage/photo.png&f=webp&format=webp',
            'src=/storage/photo.png&src=/storage/photo.png',
            'src=/storage/photo.png;w=100',
            'src=/storage/photo.png&media=42',
            'src=/storage/photo.png&disk=public',
            'src=/storage/photo.png&path=/tmp/a.png',
            'src=/storage/photo.png&refresh=1',
            'src=/storage/photo.png&mode=bytes',
            'src=/storage/photo.png&private=0',
            'src=/storage/photo.png&storage=public',
            'src=/storage/photo.png&placeholder=/fallback.png',
            'src=https://example.com/photo.png',
            'src=//example.com/photo.png',
            'src=/storage/../photo.png',
            'src=/storage/%2e%2e/photo.png',
            'src=/storage/%252e%252e/photo.png',
            'src=/storage/%00photo.png',
            'src=/storage/%z1',
            'media=01',
            'w=100',
        ] as $query) {
            $this->get('/thumbnails?'.$query)->assertUnprocessable();
        }
        $this->assertCount(1, $public->allFiles('thumbnails'));
    }

    #[Test]
    public function url_mappings_reject_links_generated_outputs_and_newly_private_files(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        Storage::set('mirror', $public);
        config(['thumbnails.http.public_paths' => ['/storage' => 'public', '/mirror' => 'mirror']]);
        PortraitFixture::write($public->path('photo.png'), 150);
        $public->setVisibility('photo.png', 'public');
        $this->assertTrue(symlink($public->path('photo.png'), $public->path('link.png')));
        $this->assertTrue(symlink($public->path(''), $public->path('link')));
        $this->get('/thumbnails?src=/storageevil/photo.png')->assertNotFound();
        $this->get('/thumbnails?src=/storage/link.png')->assertNotFound();
        $this->get('/thumbnails?src=/storage/link/photo.png')->assertNotFound();
        $this->get('/thumbnails?src=/storage/absent/unknown.png')->assertNotFound();

        $uri = '/thumbnails?src=/storage/photo.png&w=100';
        $this->get($uri)->assertOk();
        $variant = $public->allFiles('thumbnails')[0];
        $this->get('/thumbnails?src=/storage/'.$variant)->assertNotFound();
        $this->get('/thumbnails?src=/mirror/'.$variant)->assertNotFound();
        $public->setVisibility('photo.png', 'private');
        $this->get($uri)->assertNotFound();
    }

    #[Test]
    public function it_distinguishes_storage_unavailability_from_missing_sources_and_invalid_images(): void
    {
        Exceptions::fake();
        $public = Storage::fake('public', ['visibility' => 'public']);
        $public->put('broken.png', 'invalid image', 'public');
        $this->get('/thumbnails?src=/storage/missing.png')->assertNotFound();
        $this->get('/thumbnails?src=/storage/broken.png')->assertUnprocessable();
        config(['thumbnails.http.public_paths' => ['/storage' => 'unconfigured']]);
        $this->get('/thumbnails?src=/storage/photo.png')->assertServiceUnavailable();
    }

    #[Test]
    public function it_checks_size_limits_on_cache_hits_and_caps_new_variants(): void
    {
        $public = Storage::fake('public', ['visibility' => 'public']);
        PortraitFixture::write($public->path('photo.png'), 150);
        $public->setVisibility('photo.png', 'public');
        config(['thumbnails.http.max_variants' => 1]);
        $uri = '/thumbnails?src=/storage/photo.png';
        $this->get($uri.'&w=2049')->assertUnprocessable();
        $this->get($uri.'&w=100')->assertOk();
        $this->get($uri.'&f=webp&w=100')->assertOk();
        $this->get($uri.'&w=101')->assertTooManyRequests();

        foreach ([
            'max_source_pixels' => 59_999,
            'max_source_bytes' => $public->size('photo.png') - 1,
            'max_output_pixels' => 3_799,
        ] as $limit => $value) {
            $original = config('thumbnails.http.'.$limit);
            config(['thumbnails.http.'.$limit => $value]);
            $this->get($uri.'&w=100')->assertUnprocessable();
            config(['thumbnails.http.'.$limit => $original]);
        }

        $this->assertCount(1, $public->allFiles('thumbnails'));
    }

    #[Test]
    public function it_throttles_malformed_queries_before_authorization_and_keeps_user_buckets_separate(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $album = Storage::fake('album');
        PortraitFixture::write($album->path('photo.png'), 150);
        config(['thumbnails.http.requests_per_minute' => 1]);
        $calls = 0;
        Gate::define('thumbnails.view', static function (?GenericUser $user) use (&$calls): bool {
            $calls++;

            return $user !== null;
        });

        $uri = '/thumbnails?src=/album/photo.png&w=100';
        $this->get('/thumbnails?src=%z1')->assertUnprocessable();
        $this->get($uri)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame(0, $calls);
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->get($uri)->assertOk();
        $this->get($uri)->assertTooManyRequests();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->get($uri)->assertOk();
        $this->assertSame(2, $calls);
    }
}

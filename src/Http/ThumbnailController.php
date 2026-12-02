<?php

namespace ApiMedia\Thumbnails\Http;

use ApiMedia\Thumbnails\Internal\Rendering\Recipe;
use ApiMedia\Thumbnails\Internal\Rendering\RenderLimits;
use ApiMedia\Thumbnails\Internal\Storage\MissingSource;
use ApiMedia\Thumbnails\Internal\Storage\SourceAccessDenied;
use ApiMedia\Thumbnails\Internal\Storage\ThumbnailStore;
use ApiMedia\Thumbnails\Internal\Storage\VariantLimitExceeded;
use ApiMedia\Thumbnails\InvalidRecipe;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Spatie\Image\Exceptions\CouldNotLoadImage;
use Throwable;

/** @internal */
final class ThumbnailController
{
    /** @var list<string> */
    private const SERVER_OPTIONS = ['path', 'disk', 'refresh', 'mode', 'store', 'persist', 'storage', 'private', 'placeholder'];

    public function __invoke(Request $request, RateLimiter $limiter, SourceResolver $sources, ThumbnailStore $store): Response
    {
        if (config('thumbnails.http.enabled') !== true) {
            return self::failure(404);
        }

        try {
            $retryAfter = self::retryAfter($request, $limiter);
            if ($retryAfter !== null) {
                return self::failure(429, ['Retry-After' => (string) $retryAfter]);
            }

            [$selector, $value, $query] = self::parse((string) $request->server('QUERY_STRING', ''));
            $recipe = Recipe::normalize($query, allowed: Config::array('thumbnails.http.allowed'));
            $limits = new RenderLimits(
                Config::integer('thumbnails.http.max_source_pixels'),
                Config::integer('thumbnails.http.max_output_pixels'),
                Config::integer('thumbnails.http.max_side'),
                Config::integer('thumbnails.http.max_source_bytes'),
            );
            if (max($recipe['w'] ?? 0, $recipe['h'] ?? 0) > $limits->side) {
                throw new InvalidRecipe('Requested dimensions exceed the side limit.');
            }
            [$source, $private] = $sources->resolve($selector, $value);
            $thumbnail = $store->materialize(
                $source, $recipe, private: $private, limits: $limits, maxVariants: Config::integer('thumbnails.http.max_variants'),
            );

            return new Response($thumbnail->bytes(), 200, [
                'Content-Type' => $thumbnail->contentType(),
                'Cache-Control' => $private ? 'private, no-store' : 'public, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (MissingSource|SourceAccessDenied|AuthorizationException) {
            return self::failure(404);
        } catch (InvalidRecipe|CouldNotLoadImage) {
            return self::failure(422);
        } catch (VariantLimitExceeded) {
            return self::failure(429);
        } catch (Throwable $failure) {
            report($failure);

            return self::failure(503);
        }
    }

    private static function retryAfter(Request $request, RateLimiter $limiter): ?int
    {
        $user = $request->user();
        $identity = $user === null ? ['ip', $request->ip()] : [$user::class, $user->getAuthIdentifier()];
        $key = 'thumbnails:'.hash('sha256', serialize($identity));
        $cache = Cache::store(config('cache.limiter'))->getStore();
        if (! $cache instanceof LockProvider) {
            throw new RuntimeException('Thumbnail rate limiting requires a cache store with atomic locks.');
        }

        // RateLimiter initializes the timer and counter in separate cache operations.
        return $cache->lock($key.':lock', 10)->block(5, static function () use ($key, $limiter): ?int {
            if ($limiter->tooManyAttempts($key, Config::integer('thumbnails.http.requests_per_minute'))) {
                return max(1, $limiter->availableIn($key));
            }
            if ($limiter->increment($key, 60) < 1) {
                throw new RuntimeException('Cannot increment the thumbnail rate counter.');
            }

            return null;
        });
    }

    /** @return array{string,string,string} */
    private static function parse(string $query): array
    {
        $seen = [];
        $selector = null;
        $value = '';
        $recipe = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2 || $parts[1] === '' || str_contains($pair, ';') || preg_match('/%(?![0-9a-f]{2})/i', $pair)) {
                throw new InvalidRecipe('Expected a non-empty, correctly encoded query parameter.');
            }
            $key = urldecode($parts[0]);
            if (isset($seen[$key]) || in_array($key, self::SERVER_OPTIONS, true)) {
                throw new InvalidRecipe('Duplicate or reserved query parameter.');
            }
            $seen[$key] = true;
            if ($key === 'src' || $key === 'media') {
                if ($selector !== null) {
                    throw new InvalidRecipe('Expected one source.');
                }
                $selector = $key;
                $value = urldecode($parts[1]);
            } else {
                $recipe[] = $pair;
            }
        }
        if ($selector === null) {
            throw new InvalidRecipe('Missing source.');
        }

        return [$selector, $value, implode('&', $recipe)];
    }

    /** @param array<string,string> $headers */
    private static function failure(int $status, array $headers = []): Response
    {
        return new Response('', $status, ['Cache-Control' => 'private, no-store'] + $headers);
    }
}

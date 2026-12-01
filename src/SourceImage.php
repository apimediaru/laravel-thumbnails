<?php

namespace ApiMedia\Thumbnails;

use Closure;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter as LocalDisk;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\WhitespacePathNormalizer;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/** @internal The identity excludes metadata so deleted sources retain their family key. */
final readonly class SourceImage
{
    private function __construct(public string $path, public ?string $disk, private bool $http) {}

    public static function from(string|Media $source, ?string $disk = null, bool $http = false): self
    {
        if ($source instanceof Media) {
            $disk = $source->disk;
            $source = $source->getPathRelativeToRoot();
        }

        if ($disk === null) {
            if (! str_starts_with($source, '/') || str_contains($source, "\0")) {
                throw new InvalidArgumentException('Local thumbnail sources require an absolute path.');
            }

            // A preceding symlink can change where ".." goes.
            return new self(preg_replace('~/+(?:\./+)*~', '/', $source) ?? $source, null, $http);
        }

        return new self((new WhitespacePathNormalizer)->normalizePath($source), $disk, $http);
    }

    /** @return array{'local',string}|array{'s3'|'disk',string,string} */
    public function quotaIdentity(): array
    {
        clearstatcache(true);
        if ($this->disk === null) {
            return ['local', ThumbnailFiles::canonicalPath($this->path)];
        }
        $disk = Storage::disk($this->disk);
        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return ['local', ThumbnailFiles::canonicalPath($disk->path($this->path))];
        }
        if ($disk instanceof AwsS3V3Adapter) {
            return ['s3', $disk->getConfig()['bucket'], $disk->path($this->path)];
        }

        return ['disk', $this->disk, $this->path];
    }

    /** @template T
     * @param  Closure(string,string): T  $use  Receives the temp path and its SHA-256.
     * @return T
     */
    public function snapshot(Closure $use, bool $requirePublic = false, ?RenderLimits $limits = null): mixed
    {
        $byteLimit = $limits?->inputBytes;
        [$input, $assertAccess, $expectedLength] = $this->http
            ? $this->openHttp($requirePublic, $byteLimit)
            : [...$this->open($requirePublic), null];
        try {
            $temporary = tmpfile();
            if ($temporary === false) {
                throw new RuntimeException('Cannot create an image snapshot.');
            }
            try {
                $before = fstat($input);
                $assertAccess?->__invoke($before);
                $hash = hash_init('sha256');
                $length = 0;
                while (! feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($input))) {
                        throw new RuntimeException('Incomplete source snapshot.');
                    }
                    $length += strlen($chunk);
                    if ($byteLimit !== null && $length > $byteLimit) {
                        throw new InvalidRecipe('Source exceeds the byte limit.');
                    }
                    if (fwrite($temporary, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Cannot write the image snapshot.');
                    }
                    hash_update($hash, $chunk);
                }
                if ($expectedLength !== null && $length !== $expectedLength) {
                    throw new RuntimeException('The source did not return its declared byte count.');
                }
                if (! fflush($temporary)) {
                    throw new RuntimeException('Cannot flush the image snapshot.');
                }
                if (is_array($before) && ($before['mode'] & 0170000) === 0100000) {
                    $after = fstat($input);
                    $assertAccess?->__invoke($after);
                    if (! $after || $length !== $before['size'] || $before['size'] !== $after['size']
                        || $before['mtime'] !== $after['mtime'] || $before['ctime'] !== $after['ctime']) {
                        throw new RuntimeException('The source changed while taking its snapshot.');
                    }
                }
                $path = stream_get_meta_data($temporary)['uri'];

                return $use($path, hash_final($hash));
            } finally {
                fclose($temporary);
            }
        } finally {
            fclose($input);
        }
    }

    /** @return array{resource, ?Closure(array|false): void} */
    private function open(bool $requirePublic): array
    {
        $assertPublic = null;
        if ($this->disk === null) {
            $stream = @fopen(self::canonicalLocal($this->path, allowMissing: true), 'rb');
        } else {
            if ($requirePublic && ! $this->disk) {
                throw new SourceAccessDenied('Public thumbnails require a named source disk.');
            }
            $disk = Storage::disk($this->disk);
            if ($disk instanceof LocalDisk) {
                $path = $disk->path($this->path);
                $root = null;
                if ($requirePublic) {
                    $mode = self::publicMode($disk);
                    $root = $disk->path('');
                    $assertPublic = static function (array|false $stat) use ($path, $root, $mode): void {
                        self::assertPublicFile($path, $root, $mode, $stat);
                    };
                }
                self::canonicalLocal($path, $root, allowMissing: true);
            } elseif ($requirePublic && (
                ! in_array($this->disk, config('thumbnails.public_source_disks', []), true)
                || $disk->getAdapter() instanceof LocalFilesystemAdapter
            )) {
                throw new SourceAccessDenied('Public thumbnails require an explicitly public source namespace.');
            }
            $stream = $disk->readStream($this->path);
        }
        if (! is_resource($stream)) {
            throw new SourceAccessDenied('Cannot open the image stream.');
        }

        return [$stream, $assertPublic];
    }

    /** @return array{resource, ?Closure(array|false): void, ?int} */
    private function openHttp(bool $requirePublic, ?int $byteLimit): array
    {
        if ($this->disk === null || $this->disk === '') {
            throw new SourceAccessDenied('HTTP thumbnails require a named source disk.');
        }

        $disk = Storage::disk($this->disk);
        $assertAccess = null;
        $localSize = null;
        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $root = $disk->path('');
            $publicMode = $requirePublic ? self::publicMode($disk) : null;
            $current = $this->httpLocalStat($root);
            $localSize = $current['size'];
            if ($publicMode !== null && ($current['mode'] & 0177777) !== (0100000 | $publicMode)) {
                throw new SourceAccessDenied('The HTTP source file is not public.');
            }
            $assertAccess = function (array|false $opened) use ($root, $publicMode): void {
                $current = $this->httpLocalStat($root);
                if ($opened === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
                    || $opened['mode'] !== $current['mode'] || ($publicMode !== null && ($opened['mode'] & 0177777) !== (0100000 | $publicMode))) {
                    throw new SourceAccessDenied('Cannot verify access to the open source file.');
                }
            };
        } else {
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new SourceAccessDenied('HTTP thumbnail sources require a local or S3 disk.');
            }
            if ($requirePublic && ! in_array($this->disk, config('thumbnails.public_source_disks', []), true)) {
                throw new SourceAccessDenied('Public thumbnails require an explicitly public source namespace.');
            }
        }

        $identity = $this->quotaIdentity();
        foreach ([['disk', 'directory'], ['private_disk', 'private_directory']] as [$diskConfig, $directoryConfig]) {
            $output = new ThumbnailTarget(
                Storage::disk(config('thumbnails.'.$diskConfig)), config('thumbnails.'.$directoryConfig), $diskConfig === 'private_disk',
            );
            if ($output->containsSource($identity)) {
                throw new SourceAccessDenied('A thumbnail output cannot be used as an HTTP source.');
            }
        }
        if ($identity[0] === 'local' && ThumbnailFiles::contains(
            ThumbnailFiles::canonicalPath(config('thumbnails.state_directory') ?? storage_path('app/.thumbnail-state')), $identity[1],
        )) {
            throw new SourceAccessDenied('Thumbnail state cannot be used as an HTTP source.');
        }

        if ($disk instanceof AwsS3V3Adapter) {
            [$stream, $size] = $this->openS3Http($disk, $byteLimit ?? throw new RuntimeException('HTTP S3 sources require a byte limit.'));

            return [$stream, null, $size];
        }
        if ($byteLimit !== null && $localSize > $byteLimit) {
            throw new InvalidRecipe('Source exceeds the byte limit.');
        }

        $stream = $disk->getDriver()->readStream($this->path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot open the HTTP image stream.');
        }

        return [$stream, $assertAccess, null];
    }

    /** @return array{resource, int} */
    private function openS3Http(AwsS3V3Adapter $disk, int $byteLimit): array
    {
        $config = $disk->getConfig();
        $getObject = [$disk->getClient(), 'getObject'];
        if (! is_callable($getObject)) {
            throw new RuntimeException('The S3 client cannot read thumbnail sources.');
        }

        $options = $config['options'] ?? [];
        // Request one byte past the limit so a partial response can never masquerade as an entire source.
        try {
            $result = $getObject([
                'Bucket' => $config['bucket'],
                'Key' => $disk->path($this->path),
                'Range' => 'bytes=0-'.$byteLimit,
                '@http' => ['stream' => true] + ($options['@http'] ?? []),
            ] + $options);
        } catch (Throwable $failure) {
            $status = is_callable([$failure, 'getStatusCode']) ? $failure->getStatusCode() : null;
            $code = is_callable([$failure, 'getAwsErrorCode']) ? $failure->getAwsErrorCode() : null;
            if ($status === 404 && in_array($code, ['NoSuchKey', 'NotFound'], true)) {
                throw new MissingSource('The disk image file is missing.', previous: $failure);
            }
            if ($status === 416) {
                throw new InvalidRecipe('The source does not contain an image.', previous: $failure);
            }

            throw $failure;
        }

        $body = $result->get('Body');
        if (! $body instanceof StreamInterface) {
            throw new RuntimeException('S3 did not return an image stream.');
        }
        try {
            $size = filter_var($result->get('ContentLength'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $range = $result->get('ContentRange');
            if ($size === false) {
                throw new RuntimeException('S3 did not return a valid image length.');
            }
            if ($size > $byteLimit) {
                throw new InvalidRecipe('Source exceeds the byte limit.');
            }
            if ($range !== null || ($result->get('@metadata')['statusCode'] ?? null) === 206) {
                if (! is_string($range) || ! preg_match('/\Abytes 0-([0-9]+)\/([0-9]+)\z/', $range, $matches)) {
                    throw new RuntimeException('S3 did not return a valid image range.');
                }
                if ((int) $matches[2] > $byteLimit) {
                    throw new InvalidRecipe('Source exceeds the byte limit.');
                }
                if ((int) $matches[1] !== $size - 1 || (int) $matches[2] !== $size) {
                    throw new RuntimeException('S3 did not return the complete image.');
                }
            }

            $stream = $body->detach();
            if (! is_resource($stream)) {
                throw new RuntimeException('Cannot open the S3 image stream.');
            }

            return [$stream, $size];
        } finally {
            $body->close();
        }
    }

    /** @return array<int|string,int> */
    private function httpLocalStat(string $root): array
    {
        clearstatcache(true);
        $current = realpath($root);
        if ($current === false || ! is_dir($current)) {
            throw new RuntimeException('Cannot resolve the HTTP source disk root.');
        }

        $parts = explode('/', $this->path);
        $last = count($parts) - 1;
        foreach ($parts as $index => $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new SourceAccessDenied('Cannot use an ambiguous HTTP source path.');
            }
            if (! is_executable($current)) {
                throw new RuntimeException('Cannot traverse the HTTP source directory.');
            }
            $current = rtrim($current, '/').'/'.$part;
            $stat = @lstat($current);
            if ($stat === false) {
                throw new MissingSource('The local HTTP image file is missing.');
            }

            $expected = $index === $last ? 0100000 : 0040000;
            if (($stat['mode'] & 0170000) !== $expected) {
                throw new SourceAccessDenied('HTTP source paths require regular files without symbolic links.');
            }
        }

        if (realpath($current) !== $current) {
            throw new SourceAccessDenied('Cannot verify the canonical HTTP source path.');
        }

        return $stat;
    }

    private static function publicMode(FilesystemAdapter $disk): int
    {
        $config = $disk->getConfig();
        $mode = $config['permissions']['file']['public'] ?? 0644;
        if (($config['visibility'] ?? null) !== 'public' || ! is_int($mode)
            || $mode < 0 || $mode > 07777 || $mode === ($config['permissions']['file']['private'] ?? 0600)) {
            throw new SourceAccessDenied('Public thumbnails require an explicitly public local source disk with distinct file modes.');
        }

        return $mode;
    }

    private static function canonicalLocal(string $path, ?string $root = null, bool $allowMissing = false): string
    {
        clearstatcache(true);
        if ($root !== null) {
            $root = realpath($root);
            if ($root === false || ! is_dir($root)) {
                throw new SourceAccessDenied('Cannot resolve the local source disk root.');
            }
        }
        $canonical = realpath($path);
        if ($canonical !== false && ($root === null || ThumbnailFiles::contains($root, $canonical)) && is_file($canonical)) {
            return $canonical;
        }
        if ($allowMissing && $canonical === false && ! str_ends_with($path, '/')) {
            $parent = realpath(dirname($path));
            if ($parent !== false && ($root === null || ThumbnailFiles::contains($root, $parent)) && is_executable($parent)) {
                $entries = @scandir($parent);
                if ($entries !== false && ! in_array(basename($path), $entries, true)) {
                    throw new MissingSource('The local image file is missing.');
                }
            }
        }

        throw new SourceAccessDenied('Cannot resolve the local image file.');
    }

    private static function assertPublicFile(string $path, string $root, int $mode, array|false $stat): void
    {
        $current = @stat(self::canonicalLocal($path, $root));
        if ($stat === false || ($stat['mode'] & 0177777) !== (0100000 | $mode)
            || $current === false || $stat['dev'] !== $current['dev'] || $stat['ino'] !== $current['ino']
            || $stat['mode'] !== $current['mode']) {
            throw new SourceAccessDenied('Cannot verify public access to the open source file.');
        }
    }
}

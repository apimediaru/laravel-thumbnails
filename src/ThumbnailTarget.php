<?php

namespace ApiMedia\Thumbnails;

use ApiMedia\Thumbnails\Internal\Storage\ThumbnailFiles;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\WhitespacePathNormalizer;
use RuntimeException;
use Throwable;

/** @internal Physical destination of the complete variant. */
final readonly class ThumbnailTarget
{
    private string $directory;

    public function __construct(private FilesystemAdapter $disk, string $directory, private bool $private)
    {
        $this->directory = (new WhitespacePathNormalizer)->normalizePath($directory);
        if (! $this->isLocal() && ! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('Thumbnail output requires a local or S3 disk.');
        }
    }

    public static function configured(bool $private): self
    {
        $prefix = $private ? 'thumbnails.private_' : 'thumbnails.';

        return new self(Storage::disk(config($prefix.'disk')), config($prefix.'directory'), $private);
    }

    public function assertWritable(): void
    {
        if ($this->disk->getConfig()['read-only'] ?? false) {
            throw new RuntimeException('Thumbnail output requires a writable local or S3 disk.');
        }
    }

    public function localRoot(): ?string
    {
        return $this->isLocal() ? ThumbnailFiles::canonicalPath($this->disk->path('')) : null;
    }

    public function assertPrivateOutside(self $public): void
    {
        $root = $this->localRoot();
        $config = $this->disk->getConfig();
        if (($root !== null && $root === $public->localRoot()) || $this->sharesPublicBucketPath($public)
            || ($config['visibility'] ?? null) === 'public') {
            throw new RuntimeException('Private thumbnails require a separate non-public output disk.');
        }
    }

    private function sharesPublicBucketPath(self $public): bool
    {
        if ($this->disk instanceof AwsS3V3Adapter && $public->disk instanceof AwsS3V3Adapter) {
            // Different endpoints can address the same bucket.
            $publicRoot = rtrim($public->disk->path(''), '/');
            $privateLocation = $this->location();

            return $this->disk->getConfig()['bucket'] === $public->disk->getConfig()['bucket']
                && ($publicRoot === '' || $privateLocation === ''
                    || str_starts_with($privateLocation.'/', $publicRoot.'/') || str_starts_with($publicRoot.'/', $privateLocation.'/'));
        }

        return false;
    }

    public function localDirectory(): ?string
    {
        return $this->isLocal() ? $this->location() : null;
    }

    /** @return array{bool, string, string} */
    public function identity(): array
    {
        return [$this->private, $this->isLocal() ? 'local' : $this->bucket(), $this->location()];
    }

    /** @param  array{'local',string}|array{'s3'|'disk',string,string}  $identity */
    public function containsSource(array $identity): bool
    {
        if ($this->isLocal() && $identity[0] === 'local') {
            return ThumbnailFiles::contains($this->location(), $identity[1]);
        }
        if ($this->disk instanceof AwsS3V3Adapter && $identity[0] === 's3' && $this->disk->getConfig()['bucket'] === $identity[1]) {
            $directory = $this->location();

            return $directory === '' || $identity[2] === $directory || str_starts_with($identity[2], $directory.'/');
        }

        return false;
    }

    public function file(string $variant, string $format): StoredThumbnail
    {
        return new StoredThumbnail($this->disk, $this->path($variant, $format), $format, $this->private);
    }

    public function exists(string $variant, string $format): bool
    {
        $path = $this->path($variant, $format);
        if ($this->isLocal()) {
            clearstatcache(true, $this->disk->path($path));
        }

        return $this->disk->fileExists($path);
    }

    public function publish(string $variant, string $format, string $bytes, string $staging): void
    {
        $this->assertWritable();
        if ($bytes === '') {
            throw new RuntimeException('The thumbnail renderer produced an empty file.');
        }
        $path = $this->path($variant, $format);
        $config = $this->disk->getConfig();
        if ($this->disk instanceof AwsS3V3Adapter) {
            $this->putObject($this->disk, $path, $format, $bytes);

            return;
        }

        $visibility = $this->private ? 'private' : 'public';
        $destination = $this->disk->path($path);
        ThumbnailFiles::directory(dirname($destination), $config['permissions']['dir'][$visibility] ?? ($this->private ? 0700 : 0755));
        ThumbnailFiles::publish($destination, $bytes, $staging, $config['permissions']['file'][$visibility] ?? ($this->private ? 0600 : 0644));
    }

    private function putObject(AwsS3V3Adapter $disk, string $path, string $format, string $bytes): void
    {
        $config = $disk->getConfig();
        $client = $disk->getClient();
        $putObject = [$client, 'putObject'];
        $getApi = [$client, 'getApi'];
        // The AWS SDK is installed by applications that use the S3 driver.
        if (! is_callable($putObject) || ! is_callable($getApi)) {
            throw new RuntimeException('The S3 client cannot put thumbnail objects.');
        }

        $options = array_intersect_key($config['options'] ?? [], $getApi()->getOperation('PutObject')->getInput()->getMembers());
        // Every variant write replaces the full object, even on buckets that support append.
        unset($options['WriteOffsetBytes']);
        $grants = array_intersect_key($options, array_flip(['GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP']));
        if ($this->private) {
            $options = array_diff_key($options, $grants, ['ACL' => true]);
        } elseif (! isset($options['ACL']) && $grants === [] && ($config['visibility'] ?? null) === 'public') {
            $options['ACL'] = 'public-read';
        }
        $args = [
            'Bucket' => $config['bucket'],
            'Key' => $disk->path($path),
            'Body' => $bytes,
            'ContentLength' => strlen($bytes),
            'ContentType' => 'image/'.$format,
            'ContentMD5' => base64_encode(md5($bytes, binary: true)),
            'CacheControl' => $this->private ? 'private, no-store' : 'no-store',
        ] + $options;
        try {
            $putObject($args);
        } catch (Throwable $failure) {
            // A successful PUT can lose its response after the object was committed.
            try {
                $published = $disk->getDriver()->read($path);
            } catch (Throwable) {
                throw $failure;
            }
            if (hash('sha256', $published) !== hash('sha256', $bytes)) {
                throw $failure;
            }
        }
    }

    private function isLocal(): bool
    {
        return $this->disk->getAdapter() instanceof LocalFilesystemAdapter;
    }

    private function location(): string
    {
        $path = $this->disk->path($this->directory);

        return $this->isLocal() ? ThumbnailFiles::canonicalPath($path) : rtrim($path, '/');
    }

    private function bucket(): string
    {
        $config = $this->disk->getConfig();

        return json_encode([rtrim($config['endpoint'] ?? '', '/'), $config['bucket']], JSON_THROW_ON_ERROR);
    }

    private function path(string $variant, string $format): string
    {
        return ltrim($this->directory.'/'.$variant.'.'.$format, '/');
    }
}

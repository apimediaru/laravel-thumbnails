<?php

namespace ApiMedia\Thumbnails;

use Closure;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\WhitespacePathNormalizer;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** @internal The identity excludes metadata so deleted sources retain their family key. */
final readonly class SourceImage
{
    private function __construct(public string $path, public ?string $disk) {}

    public static function from(string|Media $source, ?string $disk = null): self
    {
        if ($source instanceof Media) {
            $disk = $source->disk;
            $source = $source->getPathRelativeToRoot();
        }

        if ($disk === null && ! str_starts_with($source, DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Local thumbnail sources require an absolute path.');
        }
        $normalized = (new WhitespacePathNormalizer)->normalizePath($source);

        return new self($disk === null ? DIRECTORY_SEPARATOR.$normalized : $normalized, $disk);
    }

    /** @template T
     * @param  Closure(string,string): T  $use  Receives the temp path and its SHA-256.
     * @return T
     */
    public function snapshot(Closure $use): mixed
    {
        $input = $this->open();
        try {
            $temporary = tmpfile();
            if ($temporary === false) {
                throw new RuntimeException('Cannot create an image snapshot.');
            }
            try {
                $stat = fstat($input);
                $before = is_array($stat) && ($stat['mode'] & 0170000) === 0100000 ? $stat : null;
                $hash = hash_init('sha256');
                $length = 0;
                while (! feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($input)) || fwrite($temporary, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Incomplete source snapshot.');
                    }
                    $length += strlen($chunk);
                    hash_update($hash, $chunk);
                }
                if (! fflush($temporary)) {
                    throw new RuntimeException('Cannot flush the image snapshot.');
                }
                if (is_array($before)) {
                    $after = fstat($input);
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

    /** @return resource */
    private function open()
    {
        if ($this->disk === null) {
            if (! is_file($this->path)) {
                throw new MissingSource('The local image file is missing.');
            }
            $stream = fopen($this->path, 'rb');
        } else {
            $disk = Storage::disk($this->disk);
            // An error from the adapter can mean either a missing object or a transport failure.
            try {
                $stream = $disk->readStream($this->path);
            } catch (UnableToReadFile $exception) {
                if (! $disk->exists($this->path)) {
                    throw new MissingSource('The disk image is missing.', previous: $exception);
                }
                throw $exception;
            }
            if (! is_resource($stream) && ! $disk->exists($this->path)) {
                throw new MissingSource('The disk image is missing.');
            }
        }
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot open the image stream.');
        }

        return $stream;
    }

    public function isPublic(): bool
    {
        return $this->disk === null || Storage::disk($this->disk)->getVisibility($this->path) === 'public';
    }
}

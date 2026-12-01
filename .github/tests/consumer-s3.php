<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Let uncaught acceptance failures set the PHP CLI exit status.
restore_exception_handler();

// This optional acceptance test uses an isolated prefix in a disposable S3 bucket.
$url = getenv('THUMBNAILS_PROBE_S3_URL');
[$key, $secret] = explode(':', getenv('THUMBNAILS_PROBE_S3_CREDENTIALS'), 2);
$bucket = basename($url);
$prefix = 'thumbnail-consumer-'.bin2hex(random_bytes(6));
config([
    'filesystems.disks.probe' => [
        'driver' => 's3', 'region' => getenv('THUMBNAILS_PROBE_S3_REGION'),
        'bucket' => $bucket, 'endpoint' => dirname($url), 'use_path_style_endpoint' => true,
        'key' => $key, 'secret' => $secret, 'root' => $prefix, 'throw' => true,
    ],
    'thumbnails.disk' => 'probe',
]);
$disk = Storage::disk('probe');
$source = tempnam(sys_get_temp_dir(), 's3-image');
try {
    $image = imagecreatetruecolor(8, 6);
    imagefill($image, 0, 0, 0x5577BB);
    imagepng($image, $source);
    $media = (new Media)->newFromBuilder(['id' => 98, 'disk' => 'probe', 'model_type' => User::class, 'file_name' => 'image.png']);
    $disk->put($media->getPathRelativeToRoot(), file_get_contents($source));
    $bytes = thumb($source)->width(4)->bytes();
    if (! is_string($bytes) || thumb($media)->width(4)->bytes() !== $bytes
        || thumb($media->getPathRelativeToRoot(), 'w=4', disk: 'probe')->bytes() !== $bytes) {
        throw new RuntimeException('S3 Media, direct disk and local input produced different bytes.');
    }

    $public = thumb($source, 'w=4');
    $url = $public->url();
    $files = $disk->files('thumbnails');
    if (! is_string($url) || count($files) !== 1 || $disk->get($files[0]) !== $bytes
        || $public->url(refresh: true) !== $url || $disk->files('thumbnails') !== $files) {
        throw new RuntimeException('Failed to publish and reuse the S3 variant.');
    }
} finally {
    $disk->deleteDirectory('98');
    $disk->deleteDirectory('thumbnails');
    unlink($source);
}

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

// Hydrate an actual Media Library model, including its configured path generator.
$media = (new Media)->newFromBuilder([
    'id' => 42,
    'disk' => 'public',
    'file_name' => 'café.png',
    'model_type' => User::class,
]);
$path = $media->getPathRelativeToRoot();
$image = imagecreatetruecolor(12, 9);
imagefill($image, 0, 0, 0x223344);
$source = tempnam(sys_get_temp_dir(), 'media-fixture');
try {
    imagepng($image, $source);
    Storage::disk('public')->put($path, file_get_contents($source));
    $direct = thumb($path, 'w=4', disk: 'public');
    $request = thumb($media)->width(4);
    $url = $direct->url();
    $bytes = $request->bytes();
    if ($url === null || $request->url() !== $url || ! is_string($bytes) || $bytes !== $direct->bytes()) {
        throw new RuntimeException('Media and its disk path must share one rendered variant.');
    }
    [$width, $height] = getimagesizefromstring($bytes);
    if ([$width, $height] !== [4, 3]) {
        throw new RuntimeException('Unexpected Media dimensions.');
    }
} finally {
    unlink($source);
}

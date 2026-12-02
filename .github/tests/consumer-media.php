<?php

use ApiMedia\Thumbnails\Http\SourceResolver;
use ApiMedia\Thumbnails\Internal\Storage\MissingSource;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Let uncaught acceptance failures set the PHP CLI exit status.
restore_exception_handler();

if ($argv[1] === 'revoke') {
    $media = Media::findOrFail(43);
    $media->setCustomProperty('allow_thumbnail', false)->saveOrFail();
    exit;
}

// A UUID-backed Media model rejects malformed identifiers before querying its database.
$uuidModel = new class extends Media
{
    use HasUuids;
};
$defaultModel = config('media-library.media_model');
config(['media-library.media_model' => $uuidModel::class]);
DB::enableQueryLog();
try {
    app(SourceResolver::class)->resolve('media', 'wrong-uuid');
    throw new RuntimeException('An invalid Media UUID resolved.');
} catch (MissingSource) {
    if (DB::getQueryLog() !== []) {
        throw new RuntimeException('An invalid UUID reached the database.');
    }
} finally {
    DB::disableQueryLog();
    config(['media-library.media_model' => $defaultModel]);
}

$media = new Media;
$owner = User::query()->create([
    'name' => 'Archive test',
    'email' => 'archive@example.test',
    'password' => 'archive-test',
]);
$media->forceFill([
    'id' => 42,
    'disk' => 'public',
    'conversions_disk' => 'public',
    'file_name' => 'café.png',
    'model_type' => User::class,
    'model_id' => $owner->id,
    'collection_name' => 'cover',
    'name' => 'café',
    'mime_type' => 'image/png',
    'manipulations' => [],
    'custom_properties' => [],
    'generated_conversions' => [],
    'responsive_images' => [],
]);
$image = imagecreatetruecolor(12, 9);
imagefill($image, 0, 0, 0x223344);
$source = tempnam(sys_get_temp_dir(), 'media-fixture');
try {
    imagepng($image, $source);
    $media->size = filesize($source);
    $media->saveOrFail();
    $media->refresh();
    $path = $media->getPathRelativeToRoot();
    Storage::disk('public')->put($path, file_get_contents($source), 'public');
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
    $private = $media->replicate(['uuid', 'order_column'])->forceFill([
        'id' => 43,
        'disk' => 'local',
        'conversions_disk' => 'local',
        'custom_properties' => ['allow_thumbnail' => true],
    ]);
    $private->saveOrFail();
    Storage::disk('local')->put($private->getPathRelativeToRoot(), file_get_contents($source), 'private');
    $bytes = thumb($private)->width(6)->bytes();
    if (! is_string($bytes) || file_put_contents($argv[1], $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not write the expected private HTTP response.');
    }
} finally {
    unlink($source);
}

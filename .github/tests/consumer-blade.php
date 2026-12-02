<?php

use ApiMedia\Thumbnails\Enums\Format;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
restore_exception_handler();

$image = imagecreatetruecolor(400, 150);
imagefill($image, 0, 0, 0x1166CC);
$source = tempnam(sys_get_temp_dir(), 'archive-cover');
$watermark = tempnam(sys_get_temp_dir(), 'archive-logo');
try {
    imagepng($image, $source);
    Route::get('/article', fn () => Blade::render('<img src="{{ thumb($cover, \'w=200&h=300&zc=T&aoe=1\') }}">', ['cover' => $source]));
    $response = $app->make(Kernel::class)->handle(Request::create('/article'));
    $files = Storage::disk('public')->allFiles('thumbnails');
    if ($response->getStatusCode() !== 200 || count($files) !== 1) {
        throw new RuntimeException('The consumer did not serve a Blade page with a generated variant.');
    }
    $expected = Storage::disk('public')->url($files[0]);
    $bytes = Storage::disk('public')->get($files[0]);
    if ($response->getContent() !== '<img src="'.e($expected).'">' || array_slice(getimagesizefromstring($bytes), 0, 3) !== [200, 300, IMAGETYPE_WEBP]) {
        throw new RuntimeException('The consumer did not render the expected WebP URL.');
    }
    config(['thumbnails.watermarks' => ['brand' => $watermark]]);
    $marked = thumb($source)->width(4)->watermark('brand')->format(Format::Png);
    $logo = imagecreatetruecolor(1, 1);
    $previous = null;
    foreach ([0xFF0000, 0x00FF00] as $color) {
        imagefill($logo, 0, 0, $color);
        imagepng($logo, $watermark, 0);
        touch($watermark, 1700000000);
        $url = $marked->url();
        if ($url === null || $url === $previous) {
            throw new RuntimeException('Replacing the registered logo must change the variant.');
        }
        $bytes = Storage::disk('public')->get('thumbnails/'.basename($url));
        $decoded = imagecreatefromstring($bytes);
        if (imagecolorat($decoded, imagesx($decoded) - 1, imagesy($decoded) - 1) !== $color) {
            throw new RuntimeException('The published file contains the wrong watermark.');
        }
        $previous = $url;
    }

    imagejpeg($image, $source);
    $path = 'catalog/cover.jpg';
    $disk = Storage::disk('public');
    $disk->put($path, file_get_contents($source), 'public');
    $request = thumb($path, 'w=40&format=webp', disk: 'public');
    $url = $request->url();
    $bytes = $request->bytes();
    $blade = Blade::render('{{ thumb($cover, \'w=40&format=webp\', disk: \'public\') }}', ['cover' => $path]);
    if ($url === null || $blade !== e($url) || ! is_string($bytes) || $disk->get('thumbnails/'.basename($url)) !== $bytes) {
        throw new RuntimeException('Blade and PHP must generate the same variant from the named disk.');
    }
    if (file_put_contents($argv[1], $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not write the expected public HTTP response.');
    }
} finally {
    unlink($source);
    unlink($watermark);
}

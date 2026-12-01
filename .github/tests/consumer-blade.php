<?php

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
} finally {
    unlink($source);
}

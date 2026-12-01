<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

Artisan::command('thumbnails:workbench-fixtures', function (): void {
    $cover = file_get_contents(__DIR__.'/../resources/cover.png');
    if ($cover === false || ! Storage::disk('public')->put('catalog/cover.png', $cover, 'public')) {
        throw new RuntimeException('Cannot install the Workbench cover.');
    }
});

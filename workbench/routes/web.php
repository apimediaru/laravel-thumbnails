<?php

use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Article;

Route::get('/', static fn () => view()->file(__DIR__.'/../resources/views/welcome.blade.php', [
    'article' => (new Article)->forceFill(['title' => 'Статья без обложки']),
]));

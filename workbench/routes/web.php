<?php

use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => view()->file(__DIR__.'/../resources/views/welcome.blade.php'));

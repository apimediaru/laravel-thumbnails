<?php

use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Article;

it('renders an article without a cover in Blade', function (): void {
    $this->get('/')->assertOk()->assertSee('Статья без обложки')->assertDontSee('<img', false);

    config(['thumbnails.placeholder' => '/cover.svg?x=1&y=2']);
    $this->get('/')->assertOk()->assertSee('src="/cover.svg?x=1&amp;y=2"', false);
});

it('escapes both helpers and the injected service in an HTTP Blade view', function (): void {
    Route::get('/examples', fn () => view()->file(__DIR__.'/../fixtures/examples.blade.php', [
        'article' => new Article,
    ]));
    config(['thumbnails.placeholder' => '/cover?x=1&y=2']);
    $this->get('/examples')->assertOk()
        ->assertSee('data-fluent="/cover?x=1&amp;y=2"', false)
        ->assertSee('data-short="/cover?x=1&amp;y=2"', false)
        ->assertSee('data-service="/cover?x=1&amp;y=2"', false);
});

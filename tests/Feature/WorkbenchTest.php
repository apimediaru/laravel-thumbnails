<?php

it('renders an article without a cover in Blade', function (): void {
    $this->get('/')->assertOk()->assertSee('Статья без обложки')->assertDontSee('<img', false);

    config(['thumbnails.placeholder' => '/cover.svg?x=1&y=2']);
    $this->get('/')->assertOk()->assertSee('src="/cover.svg?x=1&amp;y=2"', false);
});

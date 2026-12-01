<?php

use ApiMedia\LaravelPackageStarter\LaravelPackageStarterServiceProvider;
use Illuminate\Support\Facades\Config;

it('displays the message registered by the package', function (): void {
    $this->get('/')
        ->assertOk()
        ->assertSee('Пакет подключён и готов к разработке.');
});

it('uses the configured message', function (): void {
    Config::set(LaravelPackageStarterServiceProvider::NAME.'.message', 'Сообщение из конфигурации');

    $this->get('/')
        ->assertOk()
        ->assertSee('Сообщение из конфигурации');
});

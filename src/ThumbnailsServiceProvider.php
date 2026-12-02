<?php

namespace ApiMedia\Thumbnails;

use ApiMedia\Thumbnails\Http\ThumbnailController;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools as PackageTools;

final class ThumbnailsServiceProvider extends PackageTools\PackageServiceProvider
{
    public const NAME = 'thumbnails';

    public function packageRegistered(): void
    {
        $this->app->singleton(Thumbnails::class);

        if (! $this->app->configurationIsCached()) {
            $defaults = require __DIR__.'/../config/thumbnails.php';
            config(['thumbnails.http' => array_replace($defaults['http'], config('thumbnails.http', []))]);
        }
    }

    public function packageBooted(): void
    {
        $this->registerRoutes();
    }

    public function configurePackage(PackageTools\Package $package): void
    {
        $package
            ->name(self::NAME)
            ->hasConfigFile(self::NAME);
    }

    private function registerRoutes(): void
    {
        if (config('thumbnails.http.enabled') === true && ! $this->app->routesAreCached()) {
            Route::get('/thumbnails', ThumbnailController::class)
                ->middleware(config('thumbnails.http.middleware'))
                ->name('thumbnails.show');
        }
    }
}

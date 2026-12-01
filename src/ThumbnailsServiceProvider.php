<?php

namespace ApiMedia\Thumbnails;

use Spatie\LaravelPackageTools as PackageTools;

final class ThumbnailsServiceProvider extends PackageTools\PackageServiceProvider
{
    public const NAME = 'thumbnails';

    public function packageRegistered(): void
    {
        $this->app->singleton(Thumbnails::class);
    }

    public function configurePackage(PackageTools\Package $package): void
    {
        $package
            ->name(self::NAME)
            ->hasConfigFile(self::NAME);
    }
}

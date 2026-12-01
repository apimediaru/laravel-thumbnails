<?php

namespace ApiMedia\LaravelPackageStarter;

use Spatie\LaravelPackageTools as PackageTools;

final class LaravelPackageStarterServiceProvider extends PackageTools\PackageServiceProvider
{
    public const NAME = 'apimediaru--laravel-package-starter';

    public function configurePackage(PackageTools\Package $package): void
    {
        $package
            ->name(self::NAME)
            ->hasConfigFile(self::NAME);
    }
}

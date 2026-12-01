#!/usr/bin/env bash
set -euo pipefail

scripts_dir=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/dist"
git archive HEAD | tar -xf - -C "$tmp/dist"
package=$(composer show --self --name-only)

composer create-project --no-install --no-scripts --no-interaction laravel/laravel "$tmp/app" '^13.0'
cd "$tmp/app"
composer config repositories.release path "$tmp/dist"
COMPOSER_MIRROR_PATH_REPOS=1 composer require "$package:@dev" --update-no-dev --prefer-dist --no-interaction --no-progress
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$defaults = require "vendor/".$argv[1]."/config/thumbnails.php";
if (config("thumbnails") !== $defaults) {
    throw new RuntimeException("Package discovery did not register the default config.");
}
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, "Spatie\\Image\\")) {
        throw new RuntimeException("Empty source requested image processing: ".$class);
    }
}, prepend: true);
$request = thumb(null, "bad-option=1", disk: "missing")->width(-1)->watermark("missing");
if ($request->url(refresh: true) !== null || $request->bytes() !== null) {
    throw new RuntimeException("Unexpected empty source result.");
}
' "$package"
php artisan vendor:publish --tag=thumbnails-config
cmp "vendor/$package/config/thumbnails.php" config/thumbnails.php
php -r '$config = require "config/thumbnails.php"; $config["placeholder"] = "/cached.svg"; file_put_contents("config/thumbnails.php", "<?php return ".var_export($config, true).";");'
php artisan config:cache
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$package = json_decode(file_get_contents("vendor/".$argv[1]."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$providers = $package["extra"]["laravel"]["providers"] ?? [];
if (! $providers) {
    throw new RuntimeException("Release has no discoverable providers.");
}
foreach ($providers as $provider) {
    if (! $app->getProvider($provider)) {
        throw new RuntimeException("Laravel did not boot ".$provider);
    }
}
$service = $app->make(ApiMedia\Thumbnails\Thumbnails::class);
if (! $app->configurationIsCached() || class_exists(Spatie\MediaLibrary\MediaCollections\Models\Media::class)) {
    throw new RuntimeException("Expected cached config and no Media Library.");
}
foreach (["/cached.svg", "/provider.svg", null] as $i => $expected) {
    if ($i > 0) {
        $service->setDefaultPlaceholder($expected);
    }
    if (thumb_url(null) !== $expected || thumb_url(null, placeholder: "/local.svg") !== "/local.svg" || thumb_url(null, placeholder: null) !== null) {
        throw new RuntimeException("Placeholder precedence failed with cached config.");
    }
}
' "$package"

php "$scripts_dir/consumer-blade.php"

php artisan config:clear
composer require 'spatie/laravel-medialibrary:^11' --update-no-dev --prefer-dist --no-interaction --no-progress
php "$scripts_dir/consumer-media.php"

#!/usr/bin/env bash
set -euo pipefail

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
$key = $argv[2];
$defaults = require "vendor/".$argv[1]."/config/".$key.".php";
if ($app["config"]->get($key.".message") !== $defaults["message"]) {
    throw new RuntimeException("Package defaults missing after discovery.");
}
' "$package" apimediaru--laravel-package-starter

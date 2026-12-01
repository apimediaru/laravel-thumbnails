#!/usr/bin/env bash
set -euo pipefail

scripts_dir=$(cd "$(dirname "$0")" && pwd)
tmp=$(mktemp -d)
server=''
stop_server() {
    if [[ -n "$server" ]]; then
        kill -- -"$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
        server=''
    fi
}
cleanup() {
    local status=$?
    stop_server
    if [[ "$status" != 0 && -f "$tmp/server.log" ]]; then
        cat "$tmp/server.log" >&2
    fi
    rm -rf "$tmp"
}
trap cleanup EXIT
base_url=http://127.0.0.1:8000
start_server() {
    setsid env PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000 -t public public/index.php > "$tmp/server.log" 2>&1 &
    server=$!
    curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 1 --max-time 10 --output /dev/null "$base_url/up"
}
expect_status() {
    local expected=$1 query=$2
    local status
    shift 2
    status=$(curl --silent --show-error --max-time 10 --dump-header "$tmp/headers" --output "$tmp/body" \
        --write-out '%{http_code}' "$@" "$base_url/thumbnails?$query")
    if [[ "$status" != "$expected" ]]; then
        echo "Expected thumbnail status $expected for $query, got $status." >&2
        return 1
    fi
}
mkdir "$tmp/dist"
git archive HEAD | tar -xf - -C "$tmp/dist"
package=$(composer show --self --name-only)

composer create-project --no-install --no-scripts --no-interaction laravel/laravel "$tmp/app" '^13.0'
cd "$tmp/app"
composer config repositories.release path "$tmp/dist"
COMPOSER_MIRROR_PATH_REPOS=1 composer require "$package:@dev" --update-no-dev --prefer-dist --no-interaction --no-progress
cp .env.example .env
export CACHE_STORE=file SESSION_DRIVER=array DB_CONNECTION=sqlite DB_DATABASE="$tmp/app/database/database.sqlite"
php artisan key:generate
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
restore_exception_handler();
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
test "$(php artisan route:list --path=thumbnails --json)" = '[]'
php artisan vendor:publish --tag=thumbnails-config
cmp "vendor/$package/config/thumbnails.php" config/thumbnails.php
php -r '
$config = require "config/thumbnails.php";
$config["placeholder"] = "/cached.svg";
$config["http"]["enabled"] = true;
$config["http"]["public_paths"] = ["/storage" => "public"];
$config["http"]["requests_per_minute"] = 3;
file_put_contents("config/thumbnails.php", "<?php return ".var_export($config, true).";");
'
php artisan config:cache
php artisan route:cache
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
restore_exception_handler();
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
if (! $app->configurationIsCached() || ! $app->routesAreCached() || class_exists(Spatie\MediaLibrary\MediaCollections\Models\Media::class)) {
    throw new RuntimeException("Expected cached config and routes without Media Library.");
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

php "$scripts_dir/consumer-blade.php" "$tmp/public.webp"
start_server
expect_status 404 'media=42&w=6'
php artisan cache:clear
public_query='src=/storage/catalog/cover.jpg&w=40&format=webp'
for _ in 1 2 3; do
    expect_status 200 "$public_query"
    cmp "$tmp/public.webp" "$tmp/body"
done
grep -Eiq '^Content-Type: image/webp[[:space:]]*$' "$tmp/headers"
expect_status 429 "$public_query"
grep -Eiq '^Retry-After: [1-9][0-9]*[[:space:]]*$' "$tmp/headers"
# Concurrent requests from the same guest share the file-backed limiter.
php artisan cache:clear
pids=()
for i in {1..8}; do
    curl --silent --show-error --max-time 10 --dump-header "$tmp/headers-$i" --output "$tmp/body-$i" \
        --write-out '%{http_code}' "$base_url/thumbnails?$public_query" > "$tmp/code-$i" &
    pids+=("$!")
done
for pid in "${pids[@]}"; do wait "$pid"; done
admitted=0
for i in {1..8}; do
    case "$(cat "$tmp/code-$i")" in
        200) cmp "$tmp/public.webp" "$tmp/body-$i"; admitted=$((admitted + 1)) ;;
        429) grep -Eiq '^Retry-After: [1-9][0-9]*[[:space:]]*$' "$tmp/headers-$i" ;;
        *) echo "Unexpected status $(cat "$tmp/code-$i") in concurrent request $i" >&2; exit 1 ;;
    esac
done
test "$admitted" = 3
stop_server
php artisan cache:clear

php artisan config:clear
php artisan route:clear
composer require 'spatie/laravel-medialibrary:^11' --update-no-dev --prefer-dist --no-interaction --no-progress
cp "$scripts_dir/consumer-http-provider.php" app/Providers/AppServiceProvider.php
touch "$DB_DATABASE"
php artisan vendor:publish --tag=medialibrary-migrations
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php "$scripts_dir/consumer-media.php" "$tmp/private.webp"
find storage/app/public/thumbnails -type f | sort > "$tmp/public-before"
start_server
private_query='media=43&w=6'
owner='archive@example.test:archive-test'
expect_status 404 "$private_query"
expect_status 404 'src=/storage/43/caf%C3%A9.png&w=6' --user "$owner"
expect_status 200 "$private_query" --user "$owner"
grep -Eiq '^Content-Type: image/webp[[:space:]]*$' "$tmp/headers"
grep -Eiq '^Cache-Control:.*\bno-store\b' "$tmp/headers"
grep -Eiq '^Cache-Control:.*\bprivate\b' "$tmp/headers"
cmp "$tmp/private.webp" "$tmp/body"
variant=$(find storage/app/private/thumbnails-private -type f -name '*.webp')
cmp "$tmp/private.webp" "$variant"
find storage/app/public/thumbnails -type f | sort > "$tmp/public-after"
cmp "$tmp/public-before" "$tmp/public-after"
php "$scripts_dir/consumer-media.php" revoke
expect_status 404 "$private_query" --user "$owner"
stop_server

composer require 'league/flysystem-aws-s3-v3:^3' --update-no-dev --prefer-dist --no-interaction --no-progress
php "$scripts_dir/consumer-s3.php"

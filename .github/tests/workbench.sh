#!/usr/bin/env bash
set -euo pipefail

composer workbench:build
setsid composer workbench:serve &
server=$!
trap 'kill -- -"$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT
status=$(curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 1 --max-time 10 --output /dev/null --write-out '%{http_code}' http://127.0.0.1:8000/)
test "$status" = 200
page=$(curl --fail --silent --show-error http://127.0.0.1:8000/portrait)
path=$(php -r '
if (! preg_match("/<img src=\"([^\"]+)\"/", $argv[1], $match)) {
    exit(1);
}
echo parse_url(html_entity_decode($match[1]), PHP_URL_PATH);
' "$page")
curl --fail --silent --show-error "http://127.0.0.1:8000$path" | php -r '
$dimensions = getimagesizefromstring(stream_get_contents(STDIN));
exit($dimensions && array_slice($dimensions, 0, 3) === [200, 300, IMAGETYPE_WEBP] ? 0 : 1);
'
http_path=$(php -r '
if (! preg_match("/href=\"(\/thumbnails\?[^\"]+)\"/", $argv[1], $match)) {
    exit(1);
}
echo html_entity_decode($match[1]);
' "$page")
curl --fail --silent --show-error --max-time 10 "http://127.0.0.1:8000$http_path" | php -r '
$dimensions = getimagesizefromstring(stream_get_contents(STDIN));
exit($dimensions && array_slice($dimensions, 0, 3) === [200, 75, IMAGETYPE_WEBP] ? 0 : 1);
'

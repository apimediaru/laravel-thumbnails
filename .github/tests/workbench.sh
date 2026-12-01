#!/usr/bin/env bash
set -euo pipefail

composer workbench:build
setsid composer workbench:serve &
server=$!
trap 'kill -- -"$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT
status=$(curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 1 --max-time 10 --output /dev/null --write-out '%{http_code}' http://127.0.0.1:8000/)
test "$status" = 200

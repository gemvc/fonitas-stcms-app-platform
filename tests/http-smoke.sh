#!/usr/bin/env bash
set -euo pipefail

# Always isolated from existing local volumes. This script destroys only its own fixture.
export COMPOSE_PROJECT_NAME="fonitas-smoke-${GITHUB_RUN_ID:-local}-$$"
export FONITAS_PORT="${FONITAS_PORT:-18080}"
base="http://127.0.0.1:$FONITAS_PORT"
tmp="$(mktemp -d)"
cleanup() {
  result=$?
  if [ "$result" -ne 0 ]; then docker compose logs --tail=100 || true; fi
  docker compose down -v --remove-orphans || true
  rm -rf "$tmp"
  exit "$result"
}
trap cleanup EXIT

request() {
  local expected="$1" path="$2"
  shift 2
  local code
  code="$(curl --silent --show-error --max-time 10 --path-as-is -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@" "$base$path")"
  if [[ "$code" != "$expected" ]]; then
    echo "$path: expected $expected, got $code" >&2
    cat "$tmp/body" >&2
    return 1
  fi
}
denied() {
  local status
  status="$(curl --silent --show-error --max-time 10 --path-as-is -o "$tmp/body" -w '%{http_code}' "$base$1")"
  [[ "$status" == 400 || "$status" == 403 || "$status" == 404 ]]
}

docker compose up -d --build web
for attempt in $(seq 1 60); do
  if curl --silent --fail --max-time 2 "$base/health/live" >/dev/null; then break; fi
  sleep 2
done
request 200 /health/live
grep -q '"status":"alive"' "$tmp/body"
request 503 /health/ready
grep -q '"status":"not_ready"' "$tmp/body"
request 302 /
grep -qi '^Location: /en/' "$tmp/headers"
request 200 /en/
grep -q 'Welcome to your application website' "$tmp/body"
grep -q 'data-details' "$tmp/body"
grep -qi '^Content-Security-Policy:' "$tmp/headers"
js="$(grep -oE '/assets/build/assets/[^"]+\.js' "$tmp/body" | head -1)"
css="$(grep -oE '/assets/build/assets/[^"]+\.css' "$tmp/body" | head -1)"
request 200 "$js"
request 200 "$css"
request 200 /de/
grep -q 'Willkommen auf Ihrer Anwendungswebsite' "$tmp/body"
request 404 /_stcms/session
request 405 / -X POST
request 405 /health/ready -X POST
for path in /.env /.git/config /composer.json /vendor/autoload.php /src/Installation/Schema.php /templates/themes/default/layout.twig /en/unknown /en/../templates/themes/default/layout.twig /assets/build/.vite/manifest.json; do
  denied "$path"
done

# Migration credentials are never present in the web container.
docker compose run --rm installer
docker compose run --rm installer
request 200 /health/ready
grep -q '"status":"ready"' "$tmp/body"
# Runtime credential may read the schema but cannot create tables.
docker compose exec -T web php -r '
require "vendor/autoload.php";
$p=Fonitas\Platform\Installation\MySqlConnection::open();
try {$p->exec("CREATE TABLE forbidden_probe (id INT)"); exit(1);}
catch (PDOException $e) {if (($e->errorInfo[1] ?? null) !== 1142) {throw $e;}}'
# Check failure behavior on unavailable DB while the public website remains available.
docker compose stop db
request 200 /health/live
request 503 /health/ready
request 200 /en/
echo "Apache / STCMS / MySQL smoke tests passed."

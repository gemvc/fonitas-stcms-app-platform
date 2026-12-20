#!/usr/bin/env bash
set -euo pipefail

# Always isolated from existing local volumes. This script destroys only its own fixture.
export COMPOSE_PROJECT_NAME="fonitas-smoke-${GITHUB_RUN_ID:-local}-$$"
export FONITAS_PORT="${FONITAS_PORT:-18080}"
export MAILPIT_PORT="${MAILPIT_PORT:-18025}"
base="http://localhost:$FONITAS_PORT"
mailpit="http://localhost:$MAILPIT_PORT"
tmp="$(mktemp -d)"
cleanup() {
  result=$?
  if [ "$result" -ne 0 ]; then docker compose logs --tail=100 || true; fi
  docker compose down -v --remove-orphans || true
  rm -rf "$tmp"
  exit "$result"
}
export COMPOSE_FILE=compose.yaml:tests/compose.commerce.yaml
export FONITAS_FIXTURE_CERT_DIR="$tmp/certs"
export FONITAS_FIXTURE_CA="$tmp/ca.crt"
trap cleanup EXIT
mkdir -p "$FONITAS_FIXTURE_CERT_DIR"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=Fonitas CI Test CA' -keyout "$tmp/ca.key" -out "$FONITAS_FIXTURE_CA" 2>/dev/null
openssl req -new -newkey rsa:2048 -nodes -subj '/CN=fonitas-fixture' -keyout "$FONITAS_FIXTURE_CERT_DIR/server.key" -out "$tmp/server.csr" 2>/dev/null
printf 'subjectAltName=DNS:fonitas-fixture\nextendedKeyUsage=serverAuth\n' > "$tmp/ext"
openssl x509 -req -in "$tmp/server.csr" -CA "$FONITAS_FIXTURE_CA" -CAkey "$tmp/ca.key" -CAcreateserial -days 1 -extfile "$tmp/ext" -out "$FONITAS_FIXTURE_CERT_DIR/server.crt"
chmod 644 "$FONITAS_FIXTURE_CA" "$FONITAS_FIXTURE_CERT_DIR/server.crt"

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

retry() {
  local attempt
  for attempt in 1 2 3; do
    if "$@"; then return 0; fi
    if [[ "$attempt" != 3 ]]; then sleep "$((attempt * 10))"; fi
  done
  return 1
}
# Container registry failures should not be confused with application failures.
retry docker compose pull db mailpit
retry docker compose build web
docker compose up -d --no-build web fonitas-fixture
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

# On the 8.5 matrix leg, seed the exact Phase 2 migration history before upgrade.
if [[ "${PHP_VERSION:-8.4}" == "8.5" ]]; then
  docker compose run --rm installer php -r '
  require "vendor/autoload.php";
  $p=Fonitas\Platform\Installation\MySqlConnection::open();
  $sql=file_get_contents("database/migrations/001_foundation.sql");
  $p->exec("CREATE TABLE platform_schema_migrations (version VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL, installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");
  $p->exec($sql);
  $p->exec("INSERT INTO platform_installation (id) VALUES (1)");
  $q=$p->prepare("INSERT INTO platform_schema_migrations (version,checksum) VALUES (?,?)");
  $q->execute(["001_foundation",hash("sha256",$sql)]);'
  request 503 /health/ready
fi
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
# Identity lifecycle against the real Apache, DB, and local SMTP sink.
source tests/identity-http.sh
source tests/commerce-http.sh
source tests/licenses-http.sh
source tests/multi-app-http.sh
source tests/appearance-http.sh
source tests/runtime-license-http.sh
# Check failure behavior on unavailable DB while the public website remains available.
docker compose stop db
request 200 /health/live
request 503 /health/ready
request 200 /en/
echo "Apache / STCMS / MySQL smoke tests passed."

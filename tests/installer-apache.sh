#!/usr/bin/env bash
set -euo pipefail

work="$1"
version="$2"
container="fonitas-browser-apache-$RANDOM-$$"
image="fonitas-installer-apache-fixture:$version"
mysql_container="fonitas-browser-mysql-$RANDOM-$$"
socket="$work/apache-mysql-socket"
fixture="$work/apache-fixture"
origin="https://localhost"
token="$(printf 'b%.0s' {1..64})"
pub="$(php -r '$pair=sodium_crypto_sign_seed_keypair(hex2bin(str_repeat("0",63)."1")); echo bin2hex(sodium_crypto_sign_publickey($pair));')"
cleanup() {
  result=$?
  if [[ "$result" != 0 ]]; then
    docker exec "$container" tail -n 100 /tmp/installer-apache-error.log 2>/dev/null || true
    docker logs "$container" 2>/dev/null || true
  fi
  docker rm -f "$container" "$mysql_container" >/dev/null 2>&1 || true
  exit "$result"
}
trap cleanup EXIT
mkdir -m 700 "$fixture" "$fixture/public"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost,DNS:api.fonitas.com' -keyout "$fixture/key.pem" -out "$fixture/cert.pem" >/dev/null 2>&1
printf '%s\n' "$token" | php tools/build-installer.php \
  "$origin" "https://localhost:8443" 0.0.0-ci "$GITHUB_SHA" "$pub" "$fixture/public/install.php"
php -l "$fixture/public/install.php"

# No application source or production configuration is copied into the image.
docker build --build-arg "PHP_VERSION=$version" -f tests/installer-apache.Dockerfile -t "$image" tests
# Both containers have no external network. The only inter-container connection
# is the dedicated MySQL Unix socket. The production issuer hostname is mapped
# to loopback inside the web fixture only; no real central traffic is possible.
mkdir -m 777 "$socket"
docker run -d --network none --name "$mysql_container" \
  -e MYSQL_ROOT_PASSWORD=fixture-root -e MYSQL_DATABASE=fonitas \
  -v "$socket:/var/run/mysqld" public.ecr.aws/docker/library/mysql:8.4 >/dev/null
docker run -d --network none --name "$container" \
  --add-host api.fonitas.com:127.0.0.1 \
  -e "FIXTURE_ORIGIN=$origin" -e FIXTURE_ISSUER=https://api.fonitas.com \
  -v "$socket:/var/run/mysqld" "$image" sleep infinity >/dev/null
docker exec "$container" mkdir -p /fixture/central
docker cp tests/fixtures/fonitas/index.php "$container:/fixture/central/index.php"
docker cp tests/installer-api-apache.conf "$container:/etc/apache2/sites-available/zz-installer-api-fixture.conf"
docker exec "$container" bash -ec '
  chmod 755 /fixture /fixture/central
  chmod 644 /fixture/central/index.php
  a2ensite zz-installer-api-fixture
  printf "pdo_mysql.default_socket=/var/run/mysqld/mysqld.sock\n" > /usr/local/etc/php/conf.d/mysql-fixture.ini
'
docker exec "$container" mkdir -p /fixture/site/public /fixture/release
docker cp "$fixture/public/install.php" "$container:/fixture/site/public/install.php"
docker cp "$fixture/cert.pem" "$container:/fixture/cert.pem"
docker cp "$fixture/key.pem" "$container:/fixture/key.pem"
for name in manifest.json manifest.sig fonitas-selfhosted.zip; do
  docker cp "$work/release/$name" "$container:/fixture/release/$name"
done
docker exec "$container" bash -ec '
  chmod 755 /fixture /fixture/site /fixture/site/public /fixture/release
  chmod 644 /fixture/cert.pem /fixture/site/public/install.php /fixture/release/*
  chmod 600 /fixture/key.pem
  chown www-data:www-data /fixture/site
  apache2ctl configtest
  apache2ctl start
'
request() {
  local expected="$1" url="$2"
  shift 2
  local code
  code="$(docker exec "$container" curl --silent --show-error --max-time 180 --noproxy '*' \
    --cacert /fixture/cert.pem --path-as-is -D /tmp/installer-headers -o /tmp/installer-body \
    -w '%{http_code}' "$@" "$url")"
  if [[ "$code" != "$expected" ]]; then
    echo "$url: expected $expected, got $code" >&2
    docker exec "$container" cat /tmp/installer-body >&2
    return 1
  fi
}
body_has() {
  docker exec "$container" grep -Fq "$1" /tmp/installer-body
}
header_has() {
  docker exec "$container" grep -Fiq "$1" /tmp/installer-headers
}
post() {
  local expected="$1"
  shift
  request "$expected" "$origin/install.php" -H "Origin: $origin" \
    --data-urlencode "setup_token=$token" "$@"
}
for attempt in $(seq 1 30); do
  if docker exec "$container" curl --silent --fail --max-time 2 --noproxy '*' \
    --cacert /fixture/cert.pem "$origin/install.php" >/dev/null; then break; fi
  sleep 1
done

request 200 "$origin/install.php"
body_has "Check host requirements"
body_has "Download and verify release"
body_has "Activate and configure application"
header_has "Cache-Control: no-store"
header_has "Content-Security-Policy: default-src 'none'"
header_has "X-Frame-Options: DENY"
request 403 "http://localhost/install.php" -H "X-Forwarded-Proto: https" \
  -H "Origin: $origin" --data-urlencode "setup_token=$token"
request 403 "$origin/install.php?unexpected=1"
request 403 "$origin/install.php" -H 'Host: attacker.invalid'
request 403 "$origin/install.php" --data-urlencode "setup_token=$token"
request 403 "$origin/install.php" -H 'Origin: https://attacker.invalid' --data-urlencode "setup_token=$token"
request 403 "$origin/install.php" -H "Origin: $origin" --data-urlencode 'setup_token=bad'
post 403 --data-urlencode 'unexpected=1'
post 403 --data-urlencode 'action=check-host' --data-urlencode 'unexpected=1'
docker exec "$container" bash -ec '[[ -z "$(find /fixture/site -maxdepth 1 -name "fonitas-setup-*")" ]]'

# A legitimate operator must not be able to overwrite another public site.
docker exec "$container" sh -ec 'echo preserve > /fixture/site/public/index.html'
post 503
docker exec "$container" grep -Fxq preserve /fixture/site/public/index.html
post 503 --data-urlencode action=check-host
body_has "Host check failed: use a dedicated HTTPS document root"
docker exec "$container" rm /fixture/site/public/index.html

post 200 --data-urlencode action=check-host
body_has "Host check passed"
private="/fixture/site/fonitas-setup-$(printf '%s' "$origin" | sha256sum | cut -c1-24)"
docker exec "$container" bash -ec '
  [[ "$(stat -c "%a:%U" "$1")" == 700:www-data ]]
  [[ -z "$(find "$1" -mindepth 1 -print -quit)" ]]
' _ "$private"
post 200
body_has "Release verified and staged privately"
if docker exec "$container" grep -Fq "$token" /tmp/installer-body; then
  echo 'Response echoed setup token' >&2
  exit 1
fi
private="/fixture/site/fonitas-setup-$(printf '%s' "$origin" | sha256sum | cut -c1-24)"
stage="$(docker exec "$container" find "$private" -maxdepth 1 -type d -name 'release-*')"
docker exec "$container" bash -ec '
  private="$1"; stage="$2"
  [[ -f "$private/staged.json" && -f "$stage/vendor/autoload.php" && -f "$stage/public/index.php" && ! -e "$stage/.env" ]]
  [[ "$(stat -c "%a:%U" "$private")" == 700:www-data ]]
  [[ "$(stat -c "%a:%U" "$private/staged.json")" == 600:www-data ]]
  [[ "$(stat -c "%a:%U" "$stage/vendor/autoload.php")" == 600:www-data ]]
  printf preserve > "$stage/customer-sentinel"
' _ "$private" "$stage"
# Replaying authorized staging cannot overwrite the existing state.
post 503
docker exec "$container" grep -Fxq preserve "$stage/customer-sentinel"
docker exec "$container" bash -ec '[[ "$(find "$1" -maxdepth 1 -type d -name "release-*" | wc -l)" == 1 ]]' _ "$private"

# Neither the private stage nor the archive is reachable from the bootstrap root.
for path in "/$(basename "$private")/staged.json" "/$(basename "$private")/$(basename "$stage")/vendor/autoload.php" \
  "/vendor/autoload.php" "/.env" "/manifest.json" "/fonitas-selfhosted.zip"; do
  request 404 "$origin$path"
done
echo 'Actual HTTPS Apache installer staging, request boundary, private ownership and replay tests passed.'

# Stage 2: provision dedicated DB accounts on the disposable MySQL server.
for attempt in $(seq 1 90); do
  if docker exec "$mysql_container" mysql -h127.0.0.1 -uroot -pfixture-root -e 'SELECT 1' >/dev/null 2>&1; then break; fi
  sleep 2
done
docker exec -i "$mysql_container" mysql -uroot -pfixture-root <<'SQL'
CREATE USER 'fonitas_runtime'@'localhost' IDENTIFIED BY 'fixture-runtime';
CREATE USER 'fonitas_migrator'@'localhost' IDENTIFIED BY 'fixture-migrator';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas.* TO 'fonitas_runtime'@'localhost';
GRANT ALL PRIVILEGES ON fonitas.* TO 'fonitas_migrator'@'localhost';
SQL
db() {
  docker exec "$mysql_container" mysql -uroot -pfixture-root -N -B fonitas -e "$1" 2>/dev/null
}
enrollment="fsh_e_$(printf 'a%.0s' {1..64})"
activate() {
  local expected="$1"
  shift
  post "$expected" --data-urlencode action=activate \
    --data-urlencode "enrollment_key=$enrollment" \
    --data-urlencode db_host=localhost --data-urlencode db_port=3306 \
    --data-urlencode db_name=fonitas --data-urlencode db_user=fonitas_runtime \
    --data-urlencode db_password=fixture-runtime \
    --data-urlencode migration_user=fonitas_migrator \
    --data-urlencode migration_password=fixture-migrator --data-urlencode db_ssl_ca= \
    --data-urlencode mail_from=accounts@example.test \
    --data-urlencode mailer_dsn=smtps://account:fixture-mail@example.test:465 "$@"
}
# Confirm the local synthetic issuer actually serves its signed-key endpoint;
# otherwise a broken fixture could look like a legitimate license denial.
request 200 "https://api.fonitas.com/.well-known/jwks.json"
body_has '"keys"'
# The actual production transport verifies TLS and uses the fixed issuer.
# A fixture authority denial must not permit DB migration or activation.
docker exec "$container" sh -ec 'printf runtime_suspended > /tmp/fonitas-fixture-mode'
request 403 "https://api.fonitas.com/api/v1/license/selfhosted/refresh" \
  -H 'Content-Type: application/json' --data '{}'
activate 503
[[ -z "$(db 'SHOW TABLES')" ]]
docker exec "$container" test -f "$private/activation.json"
docker exec "$container" test ! -e "$private/activated.json"
credential_hash() {
  docker exec --user www-data "$container" php -r '
    $state=json_decode(file_get_contents($argv[1]),true,16,JSON_THROW_ON_ERROR);
    echo hash("sha256",$state["credential"]);
  ' "$stage/var/runtime-license/runtime.json"
}
before="$(credential_hash)"
docker exec "$container" rm /tmp/fonitas-fixture-mode
# The same enrollment key and persisted runtime credential can retry.
activate 200
body_has "License and database verified. Setup is closed."
body_has "$stage/public"
[[ "$(credential_hash)" == "$before" ]]
[[ "$(db 'SELECT COUNT(*) FROM platform_setup_reservation')" == 1 ]]
[[ "$(db 'SELECT COUNT(*) FROM platform_schema_migrations')" -gt 0 ]]
docker exec "$container" bash -ec '
  private="$1"; stage="$2"
  [[ "$(stat -c "%a:%U" "$private/activated.json")" == 600:www-data ]]
  [[ "$(stat -c "%a:%U" "$stage/.env")" == 600:www-data ]]
  [[ "$(stat -c "%a:%U" "$stage/var/runtime-license/runtime.json")" == 600:www-data ]]
  grep -Fxq "FONITAS_ENV=\"production\"" "$stage/.env"
  grep -Fxq "FONITAS_SELFHOSTED_FIXTURE=\"false\"" "$stage/.env"
  grep -Fxq "API_BASE_URL=\"https://api.fonitas.com/api/v1\"" "$stage/.env"
  ! grep -Eq "fixture-migrator|fsh_e_|setup_token" "$stage/.env"
' _ "$private" "$stage"
for secret in "$token" "$enrollment" fixture-runtime fixture-migrator fixture-mail; do
  if docker exec "$container" grep -Fq "$secret" /tmp/installer-body; then
    echo 'Activation response leaked a setup field' >&2
    exit 1
  fi
done
activate 503
[[ "$(db 'SELECT COUNT(*) FROM platform_setup_reservation')" == 1 ]]

# Operator cutover: use the repository application vhost, with fixture TLS and
# the exact staged public directory. Keep the synthetic issuer vhost separate.
sed -e 's#<VirtualHost \*:80>#<VirtualHost *:443>\n    ServerName localhost\n    SSLEngine on\n    SSLCertificateFile /fixture/cert.pem\n    SSLCertificateKeyFile /fixture/key.pem#' \
    -e "s#/var/www/fonitas#$stage#g" \
    docker/apache.conf > "$fixture/application.conf"
docker cp "$fixture/application.conf" "$container:/etc/apache2/sites-available/installer-application.conf"
docker exec "$container" bash -ec '
  a2dissite installer-fixture
  a2ensite installer-application
  a2enmod headers
  apache2ctl configtest
  apache2ctl restart
'
# All production runtime entry points now read the exact installed state.
for attempt in $(seq 1 30); do
  if docker exec "$container" curl --silent --fail --max-time 2 --noproxy '*' \
    --cacert /fixture/cert.pem "$origin/health/live" >/dev/null; then break; fi
  sleep 1
done
request 200 "$origin/health/live"
body_has '"status":"alive"'
request 200 "$origin/health/ready"
body_has '"status":"ready"'
request 200 "$origin/en/"
body_has "Welcome to your application website"
request 200 "$origin/de/"
body_has "Willkommen auf Ihrer Anwendungswebsite"
request 200 "$origin/en/auth/login"
# FilesMatch may deny missing PHP paths before the front controller runs.
for path in /vendor/autoload.php /.env /install.php /composer.json /var/runtime-license/runtime.json; do
  code="$(docker exec "$container" curl --silent --show-error --max-time 10 --noproxy '*' \
    --cacert /fixture/cert.pem -o /tmp/installer-body -w '%{http_code}' "$origin$path")"
  [[ "$code" == 403 || "$code" == 404 ]]
done
# The restricted runtime account must not have schema mutation privileges.
docker exec --user www-data "$container" php -r '
  $root=$argv[1]; require "$root/vendor/autoload.php";
  Fonitas\Platform\Configuration\Environment::load($root);
  try { Fonitas\Platform\Installation\MySqlConnection::open()->exec("CREATE TABLE forbidden_probe (id INT)"); exit(1); }
  catch (PDOException $e) { if (($e->errorInfo[1] ?? null) !== 1142) { throw $e; } }
' "$stage"
# Denial blocks runtime without deleting installation state; normal signed
# refresh recovers it. No provider or real Fonitas endpoint is contacted.
docker exec "$container" sh -ec 'printf runtime_suspended > /tmp/fonitas-fixture-mode'
if docker exec --user www-data "$container" php "$stage/bin/selfhosted-license.php" refresh; then
  echo 'Suspended license unexpectedly refreshed' >&2
  exit 1
fi
request 503 "$origin/health/ready"
request 503 "$origin/en/"
request 200 "$origin/health/live"
docker exec "$container" rm /tmp/fonitas-fixture-mode
docker exec --user www-data "$container" php "$stage/bin/selfhosted-license.php" refresh
request 200 "$origin/health/ready"
[[ "$(db 'SELECT COUNT(*) FROM platform_setup_reservation')" == 1 ]]
echo 'Actual HTTPS browser activation, MySQL installation, Apache cutover and runtime recovery passed.'

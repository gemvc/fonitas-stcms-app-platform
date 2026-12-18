#!/usr/bin/env bash
set -euo pipefail

work="$1"
version="$2"
container="fonitas-browser-apache-$RANDOM-$$"
image="fonitas-installer-apache-fixture:$version"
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
  docker rm -f "$container" >/dev/null 2>&1 || true
  exit "$result"
}
trap cleanup EXIT
mkdir -m 700 "$fixture" "$fixture/public"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost' -keyout "$fixture/key.pem" -out "$fixture/cert.pem" >/dev/null 2>&1
printf '%s\n' "$token" | php tools/build-installer.php \
  "$origin" "https://localhost:8443" 0.0.0-ci "$GITHUB_SHA" "$pub" "$fixture/public/install.php"
php -l "$fixture/public/install.php"

# No application source or production configuration is copied into the image.
docker build --build-arg "PHP_VERSION=$version" -f tests/installer-apache.Dockerfile -t "$image" tests
# All HTTP calls happen inside the container over loopback. There is no published
# port or external network, including during downloads from the fixture release.
docker run -d --network none --name "$container" "$image" sleep infinity >/dev/null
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
docker exec "$container" bash -ec '[[ -z "$(find /fixture/site -maxdepth 1 -name "fonitas-setup-*")" ]]'

# A legitimate operator must not be able to overwrite another public site.
docker exec "$container" sh -ec 'echo preserve > /fixture/site/public/index.html'
post 503
docker exec "$container" grep -Fxq preserve /fixture/site/public/index.html
docker exec "$container" rm /fixture/site/public/index.html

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

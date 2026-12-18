#!/usr/bin/env bash
set -euo pipefail
work="$1"
mkdir -m 700 "$work/browser" "$work/browser/public"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost' -keyout "$work/key.pem" -out "$work/cert.pem" >/dev/null 2>&1
python3 tests/release-https-server.py "$work/release" "$work/cert.pem" "$work/key.pem" "$work/port" >"$work/server.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
for i in $(seq 1 50); do
  [[ -s "$work/port" ]] && break
  sleep 0.1
done
port="$(cat "$work/port")"
base="https://localhost:$port"
origin="https://selfhosted.example.test"
pub="$(php -r '$pair=sodium_crypto_sign_seed_keypair(hex2bin(str_repeat("0",63)."1")); echo bin2hex(sodium_crypto_sign_publickey($pair));')"
# Operator readiness check uses the exact installer staging path and leaves no state.
mkdir -m 700 "$work/probe-tmp"
probe() {
  TMPDIR="$work/probe-tmp" php -d "curl.cainfo=$work/cert.pem" tools/check-release-host.php "$@"
}
probe "$base" 0.0.0-ci "$GITHUB_SHA" "$pub" >"$work/probe.out"
grep -Fq "SHA-256 $(sha256sum "$work/release/fonitas-selfhosted.zip" | cut -d' ' -f1)" "$work/probe.out"
reject_probe() {
  if probe "$@" >"$work/probe.out" 2>&1; then
    echo 'Unexpected release host verification success' >&2
    exit 1
  fi
}
reject_probe "$base" 0.0.1-ci "$GITHUB_SHA" "$pub"
reject_probe "$base" 0.0.0-ci "$(printf '0%.0s' {1..40})" "$pub"
reject_probe "$base" 0.0.0-ci "$GITHUB_SHA" "$(printf '0%.0s' {1..64})"
reject_probe "http://localhost:$port" 0.0.0-ci "$GITHUB_SHA" "$pub"
reject_probe "$base/missing" 0.0.0-ci "$GITHUB_SHA" "$pub"
# Redirect would return a valid signed release if followed.
reject_probe "$base/redirect" 0.0.0-ci "$GITHUB_SHA" "$pub"
mkdir "$work/release/corrupt"
cp "$work/release/manifest.json" "$work/release/manifest.sig" "$work/release/corrupt/"
cp "$work/release/fonitas-selfhosted.zip" "$work/release/corrupt/"
python3 - "$work/release/corrupt/fonitas-selfhosted.zip" <<'PY'
import sys
with open(sys.argv[1], "r+b") as archive:
    byte = archive.read(1)
    archive.seek(0)
    archive.write(bytes([byte[0] ^ 1]))
PY
reject_probe "$base/corrupt" 0.0.0-ci "$GITHUB_SHA" "$pub"
rm -r "$work/release/corrupt"
if TMPDIR="$work/probe-tmp" php -d "curl.cainfo=/etc/ssl/certs/ca-certificates.crt" tools/check-release-host.php \
  "$base" 0.0.0-ci "$GITHUB_SHA" "$pub" >"$work/probe.out" 2>&1; then
  echo 'Unexpected success with untrusted release host' >&2
  exit 1
fi
[[ -z "$(find "$work/probe-tmp" -mindepth 1 -print -quit)" ]]
echo 'Hosted release readiness probe verified success, refusals and cleanup.'
token="$(printf 'a%.0s' {1..64})"
script="$work/browser/public/install.php"
printf '%s\n' "$token" | php tools/build-installer.php "$origin" "$base" 0.0.0-ci "$GITHUB_SHA" "$pub" "$script"
php -l "$script"
if grep -Fq "$token" "$script"; then
  echo 'Raw authorization embedded in generated file' >&2
  exit 1
fi
request() {
  php -d "curl.cainfo=$work/cert.pem" tests/browser-installer-request.php "$script" "$1" "$origin"
}
request get | grep -q 'STATUS=200'
for mode in wrong-token foreign-origin foreign-host query http extra-field check-host-bad-token check-host-extra check-host-foreign; do
  request "$mode" | grep -q 'STATUS=403'
done
if compgen -G "$work/browser/fonitas-setup-*" >/dev/null; then
  echo 'Unauthorized request created setup state' >&2
  exit 1
fi
# Required functions may be disabled by a shared-host PHP configuration.
php -d disable_functions=link -d "curl.cainfo=$work/cert.pem" tests/browser-installer-request.php "$script" check-host "$origin" > "$work/host-check.out"
grep -q 'STATUS=503' "$work/host-check.out"
grep -q 'Host check failed: PHP' "$work/host-check.out"
if compgen -G "$work/browser/fonitas-setup-*"; then
  echo 'Failed PHP requirements created private setup state' >&2
  exit 1
fi
# Existing public files are never overwritten.
printf 'preserve' > "$work/browser/public/index.php"
request valid | grep -q 'STATUS=503'
request check-host > "$work/host-check.out"
grep -q 'STATUS=503' "$work/host-check.out"
grep -q 'Host check failed: use a dedicated HTTPS document root' "$work/host-check.out"
[[ "$(cat "$work/browser/public/index.php")" == preserve ]]
rm "$work/browser/public/index.php"
# A host check does not need release TLS trust and cannot download or stage.
php -d "curl.cainfo=/etc/ssl/certs/ca-certificates.crt" tests/browser-installer-request.php "$script" check-host "$origin" > "$work/host-check.out"
grep -q 'STATUS=200' "$work/host-check.out"
grep -q 'Host check passed' "$work/host-check.out"
private="$(find "$work/browser" -maxdepth 1 -type d -name 'fonitas-setup-*')"
[[ "$(stat -c '%a' "$private")" == 700 ]]
[[ -z "$(find "$private" -mindepth 1 -print -quit)" ]]
# Reject unsuitable permissions without repairing or replacing the operator's directory.
chmod 755 "$private"
request check-host > "$work/host-check.out"
grep -q 'STATUS=503' "$work/host-check.out"
[[ "$(stat -c '%a' "$private")" == 755 ]]
chmod 700 "$private"
# A TLS trust error cannot install; the same authorized request may retry.
php -d "curl.cainfo=/etc/ssl/certs/ca-certificates.crt" tests/browser-installer-request.php "$script" valid "$origin" | grep -q 'STATUS=503'
if compgen -G "$work/browser/fonitas-setup-*/release-*" >/dev/null; then exit 1; fi
request valid | grep -q 'STATUS=200'
private="$(find "$work/browser" -maxdepth 1 -type d -name 'fonitas-setup-*')"
[[ -f "$private/staged.json" ]]
stage="$(find "$private" -maxdepth 1 -type d -name 'release-*')"
[[ -f "$stage/vendor/autoload.php" && -f "$stage/public/index.php" && ! -f "$stage/.env" ]]
[[ "$(stat -c '%a' "$private")" == 700 && "$(stat -c '%a' "$private/staged.json")" == 600 ]]
printf 'preserve' > "$stage/customer-sentinel"
request check-host > "$work/host-check.out"
grep -q 'STATUS=200' "$work/host-check.out"
[[ "$(cat "$stage/customer-sentinel")" == preserve ]]
[[ -z "$(find "$private" -maxdepth 1 -name 'host-check-*' -print -quit)" ]]
request valid | grep -q 'STATUS=503'
[[ "$(cat "$stage/customer-sentinel")" == preserve ]]
[[ "$(find "$private" -maxdepth 1 -type d -name 'release-*' | wc -l)" == 1 ]]
# Valid signing key but wrong pinned version or commit must not create another stage.
mkdir -m 700 "$work/mismatch" "$work/mismatch/public"
script="$work/mismatch/public/install.php"
printf '%s\n' "$token" | php tools/build-installer.php "$origin" "$base" 0.0.1-ci "$GITHUB_SHA" "$pub" "$script"
request valid | grep -q 'STATUS=503'
if compgen -G "$work/mismatch/fonitas-setup-*/release-*" >/dev/null; then exit 1; fi
rm "$script"
printf '%s\n' "$token" | php tools/build-installer.php "$origin" "$base" 0.0.0-ci "$(printf '0%.0s' {1..40})" "$pub" "$script"
request valid | grep -q 'STATUS=503'
if compgen -G "$work/mismatch/fonitas-setup-*/release-*" >/dev/null; then exit 1; fi
echo 'Standalone browser installer authorization, HTTPS download, version pinning, staging and replay tests passed.'

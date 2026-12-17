#!/usr/bin/env bash
set -euo pipefail
work="$1"
version=0.0.0-rc.1
commit="$GITHUB_SHA"
php tools/build-release.php "$version" "$commit" "$work/unsigned-release" --unsigned
[[ ! -e "$work/unsigned-release/manifest.sig" ]]
seed="$(php -r 'echo bin2hex(random_bytes(32));')"
pub="$(printf '%s\n' "$seed" | php -r '$seed=hex2bin(trim(fgets(STDIN)));echo bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));')"
reject() {
  local label="$1"; shift
  if printf '%s\n' "$seed" | php tools/sign-release.php "$@" > "$work/sign-reject.log" 2>&1; then
    echo "Expected rejection: $label" >&2
    exit 1
  fi
  echo "PASS: $label"
}
reject 'foreign public key' "$version" "$commit" "$(printf '0%.0s' {1..64})" "$work/unsigned-release" "$work/wrong-key"
reject 'wrong commit' "$version" "$(printf '0%.0s' {1..40})" "$pub" "$work/unsigned-release" "$work/wrong-commit"
cp -R "$work/unsigned-release" "$work/tampered-release"
printf 'x' >> "$work/tampered-release/fonitas-selfhosted.zip"
reject 'tampered unsigned archive' "$version" "$commit" "$pub" "$work/tampered-release" "$work/bad-package"
if printf '%064d\n' 1 | php tools/sign-release.php "$version" "$commit" "$pub" "$work/unsigned-release" "$work/fixture-seed" > "$work/sign-reject.log" 2>&1; then
  echo 'Known fixture seed accepted' >&2
  exit 1
fi
printf '%s\n' "$seed" | php tools/sign-release.php "$version" "$commit" "$pub" "$work/unsigned-release" "$work/signed-release"
unset seed
php tools/verify-release.php "$version" "$commit" "$pub" "$work/signed-release"
if php tools/verify-release.php 0.0.0-rc.2 "$commit" "$pub" "$work/signed-release" > "$work/sign-reject.log" 2>&1; then
  echo 'Wrong expected version accepted' >&2
  exit 1
fi
[[ "$(find "$work/signed-release" -maxdepth 1 -type f | wc -l)" == 3 ]]
echo 'Independent release signing and verification passed.'

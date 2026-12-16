#!/usr/bin/env bash
# Resolve and install the exact proposed released dependencies, outside the app.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
command -v php >/dev/null || { echo "PHP CLI is required." >&2; exit 1; }
command -v composer >/dev/null || { echo "Composer 2 is required." >&2; exit 1; }
php -r '
if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 90000) {
    fwrite(STDERR, "PHP 8.4 or newer in the 8.x series is required.\n");
    exit(1);
}
foreach (["curl", "session", "pdo", "pdo_sqlite"] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Missing extension: " . $extension . "\n");
        exit(1);
    }
}
'

scratch="$(mktemp -d)"
trap 'rm -rf -- "$scratch"' EXIT
cp "$root/dependency-probe.json" "$scratch/composer.json"

# Do not inherit a developer's custom repository, project or cached registry.
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_ROOT_VERSION COMPOSER_IGNORE_PLATFORM_REQ COMPOSER_IGNORE_PLATFORM_REQS
export COMPOSER_HOME="$scratch/composer-home"
export COMPOSER_CACHE_DIR="$scratch/cache"
cd "$scratch"

composer update --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
composer check-platform-reqs --no-dev --no-plugins --no-interaction
php -r '
require "vendor/autoload.php";
foreach ([
    Gemvc\Stcms\Core\Bootstrap::class,
    Gemvc\Http\Client\HttpClient::class,
    Gemvc\MessageEngine\Envelope::class,
] as $class) {
    if (!class_exists($class)) {
        fwrite(STDERR, "Autoload failed: " . $class . "\n");
        exit(1);
    }
}
foreach ([
    "gemvc/library" => "5.22.6",
    "gemvc/stcms" => "2.0.0",
    "gemvc/http-client" => "1.3.0",
    "gemvc/message-engine" => "1.3.0",
] as $package => $version) {
    $installed = Composer\InstalledVersions::getPrettyVersion($package);
    if ($installed === null || ltrim($installed, "v") !== $version) {
        fwrite(STDERR, "Unexpected version of " . $package . "\n");
        exit(1);
    }
    echo $package . " " . $installed . PHP_EOL;
}
$db = new PDO("sqlite::memory:");
$db->exec("CREATE TABLE probe (id INTEGER PRIMARY KEY)");
'
echo "Dependency preflight passed. Application runtime and integration tests are still required."

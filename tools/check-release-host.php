<?php
declare(strict_types=1);

use Fonitas\Installer\BrowserSetup;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require dirname(__DIR__) . '/installer/ReleasePackage.php';
require dirname(__DIR__) . '/installer/BrowserSetup.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}
if ($argc !== 5) {
    fwrite(STDERR, "Usage: php tools/check-release-host.php RELEASE_BASE VERSION COMMIT PUBLIC_KEY_HEX\n");
    exit(2);
}

// The probe uses the exact installer download and extraction path, in disposable
// private storage. No application bootstrap, setup credential or license API.
function removeProbeDirectory(string $directory): void
{
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $path = $entry->getPathname();
        if ($entry->isLink() || !$entry->isDir()) {
            if (!unlink($path)) {
                throw new RuntimeException('Cannot remove temporary probe file.');
            }
        } elseif (!rmdir($path)) {
            throw new RuntimeException('Cannot remove temporary probe directory.');
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('Cannot remove temporary probe root.');
    }
}

$private = null;
$verified = null;
$failure = null;
try {
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 90000) {
        throw new RuntimeException('PHP 8.4 or newer PHP 8.x is required.');
    }
    foreach (['curl', 'sodium', 'zip'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('Missing PHP extension: ' . $extension);
        }
    }
    [$script, $base, $version, $commit, $key] = $argv;
    // The origin and setup hash are inert placeholders required by the shared
    // staging configuration; neither is used in requests to the release host.
    $config = BrowserSetup::settings([
        'origin' => 'https://release-check.invalid', 'release_base' => $base,
        'version' => $version, 'commit' => $commit, 'public_key' => $key,
        'setup_hash' => hash('sha256', random_bytes(32)),
    ]);
    $tmp = realpath(sys_get_temp_dir());
    if ($tmp === false || !is_dir($tmp)) {
        throw new RuntimeException('A writable temporary directory is required.');
    }
    $candidate = $tmp . '/fonitas-release-check-' . bin2hex(random_bytes(16));
    if (!mkdir($candidate, 0700)) {
        throw new RuntimeException('Cannot create private probe directory.');
    }
    // Only clean up a directory successfully created by this invocation.
    $private = $candidate;
    BrowserSetup::stage($config, $private);
    $record = file_get_contents($private . '/staged.json');
    if (!is_string($record)) {
        throw new RuntimeException('Missing verification record.');
    }
    $verified = json_decode($record, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($verified) || ($verified['version'] ?? null) !== $version
        || ($verified['commit'] ?? null) !== $commit
        || !preg_match('/\A[0-9a-f]{64}\z/', $verified['sha256'] ?? '')) {
        throw new RuntimeException('Invalid verification record.');
    }
} catch (Throwable $error) {
    // Do not dump request URLs, remote content, stack traces or local paths.
    $failure = 'Release host verification failed. Check HTTPS trust, direct HTTP 200 responses, pinned release identity, archive integrity and temporary storage.';
} finally {
    if ($private !== null) {
        try {
            removeProbeDirectory($private);
        } catch (Throwable $error) {
            $failure = 'Release probe cleanup failed. Inspect private fonitas-release-check-* temporary storage; do not use the probe as a deployment.';
        }
    }
}
if ($failure !== null) {
    fwrite(STDERR, $failure . PHP_EOL);
    exit(1);
}
echo 'Verified hosted release ' . $verified['version'] . ' (' . $verified['commit']
    . ') SHA-256 ' . $verified['sha256'] . PHP_EOL;
echo "HTTPS download and installer extraction passed. No application was activated.\n";

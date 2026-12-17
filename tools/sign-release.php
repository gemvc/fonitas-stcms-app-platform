<?php
declare(strict_types=1);

use Fonitas\Installer\ReleasePackage;

require dirname(__DIR__) . '/installer/ReleasePackage.php';

if (PHP_SAPI !== 'cli' || $argc !== 6) {
    exit("Usage: php tools/sign-release.php VERSION COMMIT PUBLIC_KEY_HEX UNSIGNED_DIR OUTPUT_DIR (signing seed via stdin)\n");
}
[$script, $version, $commit, $keyHex, $input, $output] = $argv;
if (!preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-rc\.[1-9][0-9]*)?\z/', $version)
    || !preg_match('/\A[0-9a-f]{40}\z/', $commit) || !preg_match('/\A[0-9a-f]{64}\z/', $keyHex)
    || !is_dir($input) || is_link($input) || file_exists($output) || is_link($output)) {
    throw new RuntimeException('Invalid release signing inputs.');
}
$entries = scandir($input);
if ($entries !== ['.', '..', ReleasePackage::ARCHIVE, 'manifest.json']) {
    throw new RuntimeException('Expected an unsigned bundle containing only the archive and manifest.');
}
foreach ([ReleasePackage::ARCHIVE, 'manifest.json'] as $name) {
    if (!is_file($input . '/' . $name) || is_link($input . '/' . $name)) {
        throw new RuntimeException('Invalid unsigned bundle file.');
    }
}
$json = file_get_contents($input . '/manifest.json', false, null, 0, 4097);
if (!is_string($json)) {
    throw new RuntimeException('Cannot read release manifest.');
}
$manifest = ReleasePackage::manifest($json);
if ($manifest['version'] !== $version || $manifest['commit'] !== $commit
    || filesize($input . '/' . ReleasePackage::ARCHIVE) !== $manifest['bytes']
    || !hash_equals($manifest['sha256'], (string) hash_file('sha256', $input . '/' . ReleasePackage::ARCHIVE))) {
    throw new RuntimeException('Unsigned artifact does not match expected release.');
}

$seedHex = trim((string) fgets(STDIN, 128));
if (!preg_match('/\A[0-9a-f]{64}\z/', $seedHex) || $seedHex === str_repeat('0', 64)
    || $seedHex === str_repeat('0', 63) . '1') {
    throw new RuntimeException('Missing or known fixture signing seed.');
}
$seed = hex2bin($seedHex);
sodium_memzero($seedHex);
$pair = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
$public = sodium_crypto_sign_publickey($pair);
$secret = sodium_crypto_sign_secretkey($pair);
try {
    if (!hash_equals(hex2bin($keyHex), $public)) {
        throw new RuntimeException('Signing seed does not match independently configured release public key.');
    }
    $signature = sodium_crypto_sign_detached($json, $secret);
} finally {
    sodium_memzero($secret);
    sodium_memzero($pair);
}

// Neither Composer nor Node nor code from the archive runs in this signing process.
// Validate the actual copied archive using the installer extraction rules before making metadata available.
if (!mkdir($output, 0700)) {
    throw new RuntimeException('Cannot create signed bundle directory.');
}
$archive = $output . '/' . ReleasePackage::ARCHIVE;
$validation = dirname($output) . '/verify-' . bin2hex(random_bytes(16));
if (!mkdir($validation, 0700)) {
    throw new RuntimeException('Cannot create validation directory.');
}
try {
    if (!copy($input . '/' . ReleasePackage::ARCHIVE, $archive) || !chmod($archive, 0600)) {
        throw new RuntimeException('Cannot copy release archive.');
    }
    ReleasePackage::stage($json, $signature, $public, $archive, $validation);
    foreach (['manifest.json' => $json, 'manifest.sig' => $signature] as $name => $data) {
        $path = $output . '/' . $name;
        $file = fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('Cannot create signed metadata.');
        }
        try {
            if (!chmod($path, 0600) || fwrite($file, $data) !== strlen($data) || !fflush($file)) {
                throw new RuntimeException('Cannot write signed metadata.');
            }
        } finally {
            fclose($file);
        }
    }
    echo "Verified signed release bundle created for $version ($commit).\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($validation, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($validation);
}

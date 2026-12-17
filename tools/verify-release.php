<?php
declare(strict_types=1);

use Fonitas\Installer\ReleasePackage;

require dirname(__DIR__) . '/installer/ReleasePackage.php';
if (PHP_SAPI !== 'cli' || $argc !== 5) {
    exit("Usage: php tools/verify-release.php VERSION COMMIT PUBLIC_KEY_HEX SIGNED_DIR\n");
}
[$script, $version, $commit, $keyHex, $directory] = $argv;
if (!preg_match('/\A[0-9a-f]{64}\z/', $keyHex) || !is_dir($directory) || is_link($directory)) {
    throw new RuntimeException('Invalid verification inputs.');
}
foreach (['manifest.json', 'manifest.sig', ReleasePackage::ARCHIVE] as $name) {
    if (!is_file($directory . '/' . $name) || is_link($directory . '/' . $name)) {
        throw new RuntimeException('Missing or invalid signed bundle file.');
    }
}
$manifest = file_get_contents($directory . '/manifest.json', false, null, 0, 4097);
$sig = file_get_contents($directory . '/manifest.sig', false, null, 0, 65);
$verified = ReleasePackage::verify($manifest, $sig, hex2bin($keyHex), $directory . '/' . ReleasePackage::ARCHIVE);
if ($verified['version'] !== $version || $verified['commit'] !== $commit) {
    throw new RuntimeException('Signed bundle does not match the expected release.');
}
echo "Verified release $version ($commit) SHA-256 " . $verified['sha256'] . "\n";

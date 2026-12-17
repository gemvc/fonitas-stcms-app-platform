<?php
declare(strict_types=1);

use Fonitas\Installer\ReleasePackage;

require dirname(__DIR__) . '/installer/ReleasePackage.php';

if ($argc !== 3) {
    throw new RuntimeException('Usage: release-package.php BUILD_DIR PRIVATE_TEST_DIR');
}
$build = $argv[1];
$private = $argv[2];
// Public deterministic fixture key, never provision this key in an actual installer.
$pair = sodium_crypto_sign_seed_keypair(hex2bin(str_repeat('0', 63) . '1'));
$secret = sodium_crypto_sign_secretkey($pair);
$key = sodium_crypto_sign_publickey($pair);
$json = file_get_contents($build . '/manifest.json');
$sig = file_get_contents($build . '/manifest.sig');
$archive = $build . '/' . ReleasePackage::ARCHIVE;
$stage = ReleasePackage::stage($json, $sig, $key, $archive, $private);
require $stage . '/vendor/autoload.php';
if (!\Fonitas\Platform\Website\AssetManifest::isReady($stage)
    || file_exists($stage . '/.env') || file_exists($stage . '/tests')
    || file_exists($stage . '/node_modules') || file_exists($stage . '/var')) {
    throw new RuntimeException('Unexpected staged package.');
}
$sentinel = $private . '/existing-data';
file_put_contents($sentinel, 'preserve');
$reject = static function (callable $call, string $label) use ($private): void {
    $before = scandir($private);
    try {
        $call();
    } catch (Throwable $error) {
        if (str_starts_with($label, 'signed unsafe path:') && $error->getMessage() !== 'Unsafe ZIP entry.') {
            throw new RuntimeException('Unexpected rejection for ' . $label, 0, $error);
        }
        if (scandir($private) !== $before) {
            throw new RuntimeException('Failed stage left files: ' . $label);
        }
        echo "PASS: $label\n";
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $label);
};
$reject(fn () => ReleasePackage::stage($json . ' ', $sig, $key, $archive, $private), 'altered manifest');
$reject(fn () => ReleasePackage::stage($json, str_repeat("\0", 64), $key, $archive, $private), 'bad signature');
$reject(fn () => ReleasePackage::stage($json, $sig, random_bytes(32), $archive, $private), 'untrusted key');
$tampered = $private . '/tampered.zip';
copy($archive, $tampered);
$handle = fopen($tampered, 'r+b');
$first = fread($handle, 1);
rewind($handle);
fwrite($handle, chr(ord($first) ^ 1));
fclose($handle);
$reject(fn () => ReleasePackage::stage($json, $sig, $key, $tampered, $private), 'altered archive, same size');
foreach ([
    ['../escape.php', 0100600],
    ['/absolute.php', 0100600],
    ['src/../../escape.php', 0100600],
    ['src/link', 0120777],
    ['var/runtime-license/state.json', 0100600],
    ['vendor/.env', 0100600],
    ['public/assets/build/assets/evil.php', 0100600],
] as $i => [$path, $mode]) {
    $bad = $private . '/bad-' . $i . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($bad, ZipArchive::CREATE | ZipArchive::EXCL) !== true
        || !$zip->addFromString($path, 'unsafe')
        || !$zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, $mode << 16)
        || !$zip->close()) {
        throw new RuntimeException('Cannot build attack fixture.');
    }
    $m = ReleasePackage::manifest($json);
    $m['bytes'] = filesize($bad);
    $m['sha256'] = hash_file('sha256', $bad);
    $badJson = json_encode($m, JSON_THROW_ON_ERROR);
    $badSig = sodium_crypto_sign_detached($badJson, $secret);
    $reject(fn () => ReleasePackage::stage($badJson, $badSig, $key, $bad, $private), 'signed unsafe path: ' . $path);
}
if (file_get_contents($sentinel) !== 'preserve') {
    throw new RuntimeException('Existing data changed.');
}
echo "PASS: genuine release staged; existing data preserved\n";

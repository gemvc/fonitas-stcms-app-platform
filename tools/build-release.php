<?php
declare(strict_types=1);

use Fonitas\Installer\ReleasePackage;

require dirname(__DIR__) . '/installer/ReleasePackage.php';

if (PHP_SAPI !== 'cli' || ($argc !== 4 && !($argc === 5 && $argv[4] === '--unsigned'))) {
    exit("Usage: php tools/build-release.php VERSION COMMIT OUTPUT_DIR [--unsigned] (otherwise 32-byte Ed25519 seed as hex via stdin)\n");
}
$unsigned = $argc === 5;
$root = dirname(__DIR__);
$output = $argv[3];
$manifest = [
    'format' => 1, 'version' => $argv[1], 'commit' => $argv[2],
    'archive' => ReleasePackage::ARCHIVE, 'bytes' => 1, 'sha256' => str_repeat('0', 64),
];
ReleasePackage::manifest(json_encode($manifest, JSON_THROW_ON_ERROR));
if (file_exists($output) || is_link($output) || !mkdir($output, 0700)) {
    throw new RuntimeException('Output must be a new directory.');
}
$keyPair = $secret = null;
if (!$unsigned) {
    $seedHex = trim((string) fgets(STDIN, 128));
    if (!preg_match('/\A[0-9a-f]{64}\z/', $seedHex)) {
        throw new RuntimeException('Invalid signing seed.');
    }
    $seed = hex2bin($seedHex);
    sodium_memzero($seedHex);
    $keyPair = sodium_crypto_sign_seed_keypair($seed);
    sodium_memzero($seed);
    $secret = sodium_crypto_sign_secretkey($keyPair);
}
$archive = $output . '/' . ReleasePackage::ARCHIVE;
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Cannot create archive.');
}
try {
    $paths = ['.env.example', 'composer.json', 'composer.lock', 'public/index.php'];
    foreach (['src', 'bin', 'config', 'components', 'pages', 'templates', 'database/migrations', 'vendor', 'public/assets/build', 'third-party'] as $directory) {
        if (!is_dir($root . '/' . $directory) || is_link($root . '/' . $directory)) {
            throw new RuntimeException('Required release directory missing.');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isFile()) {
                throw new RuntimeException('Unexpected nonregular release input.');
            }
            $name = substr($entry->getPathname(), strlen($root) + 1);
            // Repository metadata and secret dotenv files are never distributed.
            if (preg_match('#(?:^|/)\.(?:git[^/]*|env[^/]*)(?:/|$)#i', $name)) {
                if (!str_starts_with($name, 'vendor/')) {
                    throw new RuntimeException('Unexpected private release input.');
                }
                continue;
            }
            $paths[] = $name;
        }
    }
    sort($paths, SORT_STRING);
    if (count($paths) > ReleasePackage::MAX_ENTRIES) {
        throw new RuntimeException('Too many release files.');
    }
    $total = 0;
    foreach ($paths as $name) {
        $path = $root . '/' . $name;
        if (!ReleasePackage::allowed($name) || !is_file($path) || is_link($path)) {
            throw new RuntimeException('Invalid release input: ' . $name);
        }
        $bytes = filesize($path);
        if ($bytes === false || $bytes > ReleasePackage::MAX_FILE || ($total += $bytes) > ReleasePackage::MAX_BYTES
            || !$zip->addFile($path, $name)
            || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
            throw new RuntimeException('Cannot package release input.');
        }
    }
    if (!$zip->close()) {
        throw new RuntimeException('Cannot finalize archive.');
    }
    chmod($archive, 0600);
    $manifest['bytes'] = filesize($archive);
    $manifest['sha256'] = hash_file('sha256', $archive);
    $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    ReleasePackage::manifest($json);
    $metadata = ['manifest.json' => $json];
    if (!$unsigned) {
        $metadata['manifest.sig'] = sodium_crypto_sign_detached($json, $secret);
    }
    foreach ($metadata as $name => $contents) {
        if (file_put_contents($output . '/' . $name, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException('Cannot write release metadata.');
        }
        chmod($output . '/' . $name, 0600);
    }
    fwrite(STDOUT, $unsigned ? "Unsigned package created. Not installable until independently signed.\n"
        : "Release package created. Verify against the independently provisioned public key before use.\n");
} finally {
    if ($secret !== null) {
        sodium_memzero($secret);
    }
    if ($keyPair !== null) {
        sodium_memzero($keyPair);
    }
}

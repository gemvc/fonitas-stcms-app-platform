<?php
declare(strict_types=1);

use Fonitas\Installer\BrowserSetup;

if (PHP_SAPI !== 'cli' || $argc !== 7) {
    exit("Usage: php tools/build-installer.php ORIGIN RELEASE_BASE VERSION COMMIT PUBLIC_KEY_HEX OUTPUT_FILE (64 lowercase hex setup token via stdin)\n");
}
$root = dirname(__DIR__);
require $root . '/installer/BrowserSetup.php';
$token = trim((string) fgets(STDIN, 128));
if (!preg_match('/\A[0-9a-f]{64}\z/', $token)) {
    throw new RuntimeException('Invalid setup authorization.');
}
$config = BrowserSetup::settings([
    'origin' => $argv[1], 'release_base' => $argv[2], 'version' => $argv[3],
    'commit' => $argv[4], 'public_key' => $argv[5], 'setup_hash' => hash('sha256', $token),
]);
sodium_memzero($token);
// Concatenate audited PHP source in the same namespace. The resulting file is standalone.
$first = file_get_contents($root . '/installer/ReleasePackage.php');
$second = file_get_contents($root . '/installer/BrowserSetup.php');
$third = file_get_contents($root . '/installer/SetupActivation.php');
$prefix = "<?php\ndeclare(strict_types=1);\n\nnamespace Fonitas\\Installer;\n";
if (!is_string($first) || !is_string($second) || !is_string($third) || !str_starts_with($first, $prefix) || !str_starts_with($second, $prefix) || !str_starts_with($third, $prefix)) {
    throw new RuntimeException('Unexpected installer source.');
}
$payload = $first . "\n" . substr($second, strlen($prefix)) . "\n" . substr($third, strlen($prefix)) . "\nBrowserSetup::serve("
    . var_export($config, true) . ", __FILE__);\n";
$out = fopen($argv[6], 'xb');
if ($out === false) {
    throw new RuntimeException('Installer output must not already exist.');
}
try {
    if (!chmod($argv[6], 0600) || fwrite($out, $payload) !== strlen($payload) || !fflush($out)) {
        throw new RuntimeException('Cannot write installer.');
    }
} finally {
    fclose($out);
}
echo "Standalone installer generated. Distribute the setup authorization separately.\n";

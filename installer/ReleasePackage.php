<?php
declare(strict_types=1);

namespace Fonitas\Installer;

use RuntimeException;
use ZipArchive;

/** Standalone release format v1. No Composer dependency or network trust bootstrap. */
final class ReleasePackage
{
    public const MAX_BYTES = 536870912;
    public const MAX_FILE = 67108864;
    public const MAX_ENTRIES = 30000;
    public const ARCHIVE = 'fonitas-selfhosted.zip';

    /** @return array{format:int,version:string,commit:string,archive:string,bytes:int,sha256:string} */
    public static function manifest(string $json): array
    {
        if (strlen($json) > 4096) {
            throw new RuntimeException('Manifest too large.');
        }
        $m = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($m) || array_keys($m) !== ['format', 'version', 'commit', 'archive', 'bytes', 'sha256']
            || $m['format'] !== 1 || $m['archive'] !== self::ARCHIVE
            || !is_string($m['version']) || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-zA-Z0-9.-]+)?\z/', $m['version'])
            || !is_string($m['commit']) || !preg_match('/\A[0-9a-f]{40}\z/', $m['commit'])
            || !is_int($m['bytes']) || $m['bytes'] < 1 || $m['bytes'] > self::MAX_BYTES
            || !is_string($m['sha256']) || !preg_match('/\A[0-9a-f]{64}\z/', $m['sha256'])) {
            throw new RuntimeException('Invalid release manifest.');
        }
        return $m;
    }

    /** The key MUST come from a trusted installer, never from the manifest/download server. */
    public static function verify(string $json, string $signature, string $publicKey, string $archive): array
    {
        if (strlen($json) > 4096 || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $json, $publicKey)) {
            throw new RuntimeException('Invalid release signature.');
        }
        $m = self::manifest($json);
        if (!is_file($archive) || is_link($archive) || filesize($archive) !== $m['bytes']
            || !hash_equals($m['sha256'], (string) hash_file('sha256', $archive))) {
            throw new RuntimeException('Release archive integrity check failed.');
        }
        return $m;
    }

    /** Only runtime paths are legal; no installer state, credentials or development fixtures. */
    public static function allowed(string $name): bool
    {
        if ($name === '.env.example' || in_array($name, ['composer.json', 'composer.lock', 'public/index.php'], true)) {
            return true;
        }
        if (strlen($name) > 512 || preg_match('/[\x00-\x1f\x7f\\\\:]/', $name)) {
            return false;
        }
        if (!preg_match('#\A(?:src|bin|config|components|pages|templates|vendor|database/migrations|public/assets/build|third-party)/#', $name)) {
            return false;
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || str_starts_with(strtolower($segment), '.env')
                || str_starts_with(strtolower($segment), '.git')
                || str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                return false;
            }
        }
        // Public assets must never introduce additional executable entry points.
        if (str_starts_with($name, 'public/') && !preg_match('#\Apublic/assets/build/(?:\.vite/manifest\.json|assets/[A-Za-z0-9_.-]+\.(?:js|css))\z#', $name)) {
            return false;
        }
        return true;
    }

    /** Verify and extract into a newly-created 0700 child of a trusted private directory.
     * Input archive and parent must be controlled by the local installer account.
     * Never point the caller at an existing live installation.
     */
    public static function stage(string $json, string $signature, string $publicKey, string $archive, string $privateParent): string
    {
        self::verify($json, $signature, $publicKey, $archive);
        $parent = realpath($privateParent);
        if ($parent === false || is_link($privateParent) || !is_dir($parent)
            || (fileperms($parent) & 0777) !== 0700) {
            throw new RuntimeException('Private staging directory required.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid ZIP.');
        }
        $stage = $parent . '/release-' . bin2hex(random_bytes(16));
        $created = [];
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new RuntimeException('Invalid entry count.');
            }
            $names = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';
                $size = $stat['size'] ?? -1;
                if (!self::allowed($name) || !is_int($size) || $size < 0 || $size > self::MAX_FILE
                    || isset($names[strtolower($name)])
                    || !$zip->getExternalAttributesIndex($i, $os, $attributes)
                    || $os !== ZipArchive::OPSYS_UNIX
                    || (($attributes >> 16) & 0170000) !== 0100000
                    || ($stat['encryption_method'] ?? -1) !== ZipArchive::EM_NONE) {
                    throw new RuntimeException('Unsafe ZIP entry.');
                }
                $total += $size;
                if ($total > self::MAX_BYTES) {
                    throw new RuntimeException('Release expands beyond limit.');
                }
                $names[strtolower($name)] = true;
            }
            foreach (array_keys($names) as $name) {
                for ($dir = dirname($name); $dir !== '.'; $dir = dirname($dir)) {
                    if (isset($names[$dir])) {
                        throw new RuntimeException('Conflicting archive paths.');
                    }
                }
            }
            foreach (['composer.lock', '.env.example', 'vendor/autoload.php', 'public/index.php',
                'public/assets/build/.vite/manifest.json', 'bin/install.php', 'bin/selfhosted-license.php'] as $required) {
                if (!isset($names[strtolower($required)]) || $zip->locateName($required) === false) {
                    throw new RuntimeException('Incomplete release.');
                }
            }
            if (!mkdir($stage, 0700)) {
                throw new RuntimeException('Cannot create staging directory.');
            }
            $created[] = $stage;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $target = $stage . '/' . $stat['name'];
                $missing = [];
                for ($dir = dirname($target); !is_dir($dir); $dir = dirname($dir)) {
                    $missing[] = $dir;
                }
                foreach (array_reverse($missing) as $dir) {
                    if (!mkdir($dir, 0700)) {
                        throw new RuntimeException('Cannot create release directory.');
                    }
                    $created[] = $dir;
                }
                $in = $zip->getStreamIndex($i);
                if ($in === false) {
                    throw new RuntimeException('Cannot read release entry.');
                }
                $out = fopen($target, 'xb');
                if ($out === false) {
                    fclose($in);
                    throw new RuntimeException('Cannot create release file.');
                }
                $created[] = $target;
                try {
                    if (!chmod($target, 0600) || stream_copy_to_stream($in, $out, $stat['size'] + 1) !== $stat['size']
                        || !feof($in) || !fflush($out)) {
                        throw new RuntimeException('Incomplete release entry.');
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
            }
            return $stage;
        } catch (\Throwable $error) {
            foreach (array_reverse($created) as $path) {
                if (is_dir($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            throw $error;
        } finally {
            $zip->close();
        }
    }
}

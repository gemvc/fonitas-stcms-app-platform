<?php

declare(strict_types=1);

namespace Fonitas\Platform\Security;

use Fonitas\Platform\Configuration\Environment;
use RuntimeException;

/**
 * Fast, authenticated at-rest encryption for sensitive database columns and
 * private server-side token files using PHP's built-in libsodium
 * (XChaCha20-Poly1305-IETF AEAD + KDF subkeys + HMAC-SHA256 blind indexes).
 *
 * Envelope format: `enc:v1:<8-hex-kid>:<base64(24-byte-nonce || ciphertext)>`
 *
 * - Single master key: `APP_ENCRYPTION_KEY` (base64-encoded 32 bytes).
 * - Seamless zero-downtime rotation: optional `APP_ENCRYPTION_KEY_PREVIOUS`.
 * - Backward-compatible reads: legacy plaintext values without `enc:v1:` are
 *   returned untouched so existing installations upgrade without downtime.
 */
final readonly class DataCipher
{
    public const PREFIX = 'enc:v1:';
    private const KEY_BYTES = 32;
    private const KDF_SUBKEY_AEAD = 1;
    private const KDF_SUBKEY_BLIND = 2;
    private const KDF_CTX_AEAD = 'FONAEAD1';
    private const KDF_CTX_BLIND = 'FONBLND1';

    /** @var array<string, string> kid => raw 32-byte master key */
    private array $keyRing;

    private ?string $activeKid;

    private function __construct(
        #[\SensitiveParameter] ?string $activeKey,
        #[\SensitiveParameter] ?string $previousKey = null,
    ) {
        $ring = [];
        $activeKid = null;
        if ($activeKey !== null) {
            $activeKid = self::keyId($activeKey);
            $ring[$activeKid] = $activeKey;
        }
        if ($previousKey !== null) {
            $prevKid = self::keyId($previousKey);
            $ring[$prevKid] = $previousKey;
        }
        $this->keyRing = $ring;
        $this->activeKid = $activeKid;
    }

    /** Generate a cryptographically secure base64-encoded 32-byte master key. */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(self::KEY_BYTES));
    }

    /** Build a disabled pass-through cipher (for installations without APP_ENCRYPTION_KEY). */
    public static function disabled(): self
    {
        return new self(null, null);
    }

    /** Build from explicit base64-encoded 32-byte keys (for tests and CLI tools). */
    public static function fromBase64(
        #[\SensitiveParameter] string $activeBase64,
        #[\SensitiveParameter] ?string $previousBase64 = null,
    ): self {
        $active = self::decodeKey($activeBase64, 'APP_ENCRYPTION_KEY');
        $previous = ($previousBase64 !== null && trim($previousBase64) !== '')
            ? self::decodeKey($previousBase64, 'APP_ENCRYPTION_KEY_PREVIOUS')
            : null;
        return new self($active, $previous);
    }

    /**
     * Load from process/dotenv configuration.
     * Returns a pass-through cipher when APP_ENCRYPTION_KEY is unset; fails
     * closed if a configured key is malformed.
     */
    public static function fromEnvironment(): self
    {
        $activeRaw = trim(Environment::value('APP_ENCRYPTION_KEY'));
        if ($activeRaw === '') {
            return self::disabled();
        }
        $prevRaw = trim(Environment::value('APP_ENCRYPTION_KEY_PREVIOUS'));
        return self::fromBase64($activeRaw, $prevRaw !== '' ? $prevRaw : null);
    }

    public function isEnabled(): bool
    {
        return $this->activeKid !== null;
    }

    public function activeKeyId(): ?string
    {
        return $this->activeKid;
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    /**
     * Return true when $stored is either legacy plaintext or encrypted under a
     * non-active key ID and should be re-encrypted under the active master key.
     */
    public function needsRotation(string $stored): bool
    {
        if ($this->activeKid === null) {
            return false;
        }
        if (!self::isEncrypted($stored)) {
            return true;
        }
        $rest = substr($stored, strlen(self::PREFIX));
        $sep = strpos($rest, ':');
        if ($sep !== 8) {
            return true;
        }
        return substr($rest, 0, $sep) !== $this->activeKid;
    }

    /**
     * Idempotently decrypt $stored (plaintext, previous key, or active key) and
     * re-encrypt it under the active key. Returns null when already up to date.
     */
    public function reencrypt(string $stored, string $aad = ''): ?string
    {
        if (!$this->needsRotation($stored)) {
            return null;
        }
        $plain = $this->decrypt($stored, $aad);
        return $this->encrypt($plain, $aad);
    }

    /**
     * Encrypt a plaintext value bound to optional Additional Authenticated Data (AAD),
     * e.g. `table:column:row_id`, to prevent cross-row ciphertext swapping.
     */
    public function encrypt(#[\SensitiveParameter] string $plaintext, string $aad = ''): string
    {
        if ($this->activeKid === null) {
            return $plaintext;
        }
        $master = $this->keyRing[$this->activeKid];
        $subkey = sodium_crypto_kdf_derive_from_key(self::KEY_BYTES, self::KDF_SUBKEY_AEAD, self::KDF_CTX_AEAD, $master);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $subkey);
        return self::PREFIX . $this->activeKid . ':' . base64_encode($nonce . $ciphertext);
    }

    /**
     * Decrypt an `enc:v1:...` value (supporting active and previous rotation keys).
     * Transparently returns legacy unencrypted values without the `enc:v1:` prefix.
     */
    public function decrypt(string $stored, string $aad = ''): string
    {
        if (!self::isEncrypted($stored)) {
            return $stored;
        }
        if ($this->keyRing === []) {
            throw new RuntimeException('Encrypted data requires APP_ENCRYPTION_KEY.');
        }
        $rest = substr($stored, strlen(self::PREFIX));
        $sep = strpos($rest, ':');
        if ($sep !== 8) {
            throw new RuntimeException('Malformed encrypted payload.');
        }
        $kid = substr($rest, 0, $sep);
        $payload = base64_decode(substr($rest, $sep + 1), true);
        $nonceLen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (!is_string($payload) || strlen($payload) < $nonceLen + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new RuntimeException('Malformed encrypted payload.');
        }

        $candidates = [];
        if (isset($this->keyRing[$kid])) {
            $candidates[] = $this->keyRing[$kid];
        } else {
            // Fallback across keyring in case of external kid alias.
            foreach ($this->keyRing as $k) {
                $candidates[] = $k;
            }
        }

        $nonce = substr($payload, 0, $nonceLen);
        $ciphertext = substr($payload, $nonceLen);
        foreach ($candidates as $master) {
            $subkey = sodium_crypto_kdf_derive_from_key(self::KEY_BYTES, self::KDF_SUBKEY_AEAD, self::KDF_CTX_AEAD, $master);
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $subkey);
            if (is_string($plain)) {
                return $plain;
            }
        }
        throw new RuntimeException('Unable to decrypt protected data.');
    }

    /**
     * Deterministic keyed HMAC-SHA256 blind index for exact-match lookups on
     * encrypted columns (e.g. email) without exposing plaintext in indexes.
     */
    public function blindIndex(#[\SensitiveParameter] string $value, string $context): string
    {
        if ($this->activeKid === null) {
            throw new RuntimeException('Blind index requires APP_ENCRYPTION_KEY.');
        }
        $master = $this->keyRing[$this->activeKid];
        $subkey = sodium_crypto_kdf_derive_from_key(self::KEY_BYTES, self::KDF_SUBKEY_BLIND, self::KDF_CTX_BLIND, $master);
        return hash_hmac('sha256', $context . "\0" . strtolower(trim($value)), $subkey);
    }

    private static function decodeKey(#[\SensitiveParameter] string $base64, string $envName): string
    {
        $raw = base64_decode(trim($base64), true);
        if (!is_string($raw) || strlen($raw) !== self::KEY_BYTES) {
            throw new RuntimeException("{$envName} must be a base64-encoded 32-byte key.");
        }
        return $raw;
    }

    private static function keyId(#[\SensitiveParameter] string $rawKey): string
    {
        return substr(hash('sha256', $rawKey), 0, 8);
    }
}

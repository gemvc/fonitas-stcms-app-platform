<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

/** Extract a central recovery URI, never navigate to or fetch an arbitrary URL. */
final readonly class PurchaseLink
{
    private function __construct(public string $licenseId, #[\SensitiveParameter] public string $url) {}

    public static function parse(RemoteConfig $config, #[\SensitiveParameter] mixed $input): ?self
    {
        if (!is_string($input) || strlen($input) > 8192) {
            return null;
        }
        $input = trim($input);
        $parts = parse_url($input);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (isset($parts['fragment'])) {
            if (!in_array($parts['host'] ?? '', ['www.fonitas.com', 'fonitas.com'], true)
                || ($parts['port'] ?? 443) !== 443 || !str_starts_with($parts['fragment'], 'recovery=')) {
                return null;
            }
            $input = rawurldecode(substr($parts['fragment'], 9));
            $parts = parse_url($input);
        }
        $base = parse_url($config->base);
        if (!is_array($parts) || !is_array($base) || strlen($input) > 4096
            || preg_match('/[\x00-\x20\x7f\\\\]/', $input)
            || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== ($base['host'] ?? '')
            || ($parts['port'] ?? 443) !== ($base['port'] ?? 443)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || !isset($parts['query']) || !preg_match('#^/api/v1/license/purchases/([0-9a-f-]{36})$#D', $parts['path'] ?? '', $match)
            || !Identifiers::uuid($match[1])) {
            return null;
        }
        return new self($match[1], $input);
    }
}

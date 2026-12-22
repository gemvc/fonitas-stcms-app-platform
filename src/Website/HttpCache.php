<?php

declare(strict_types=1);

namespace Fonitas\Platform\Website;

/**
 * HTTP conditional cache (RFC 9110 If-None-Match) and defense-in-depth
 * security header helpers shared by public front-controller and media endpoints.
 */
final class HttpCache
{
    /**
     * Match a server-computed ETag value (unquoted token, e.g. SHA-256 hex)
     * against a client If-None-Match header per RFC 9110 §13.1.2 (weak comparison,
     * supporting strong `"tag"`, weak `W/"tag"`, comma-separated lists, and `*`).
     */
    public static function matchesIfNoneMatch(string $etagToken, string $headerValue): bool
    {
        $headerValue = trim($headerValue);
        if ($headerValue === '' || $etagToken === '') {
            return false;
        }
        if ($headerValue === '*') {
            return true;
        }
        $expected = '"' . $etagToken . '"';
        foreach (explode(',', $headerValue) as $candidate) {
            $tag = trim($candidate);
            if ($tag === '') {
                continue;
            }
            if (str_starts_with($tag, 'W/')) {
                $tag = substr($tag, 2);
            }
            if (hash_equals($expected, $tag)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Baseline defense-in-depth HTTP security headers matching docker/apache.conf
     * so shared-hosting or non-Docker deployments remain protected even when
     * mod_headers is absent.
     *
     * @return array<string, string>
     */
    public static function securityHeaders(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'",
        ];
    }
}

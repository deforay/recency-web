<?php

namespace Application\Service;

/** The headers that tell the browser what a page of Recency may do. */
final class SecurityHeaders
{
    /** @return string[] */
    public static function lines(string $inteLisUrl, bool $isHttps): array
    {
        // InteLIS and Recency open each other's sign-out in a hidden frame
        $url = parse_url($inteLisUrl);
        $inteLis = isset($url['scheme'], $url['host'])
            ? ' ' . $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '')
            : '';
        $lines = [
            // Files, forms and requests work only with our own server. A script block needs the
            // code of the page. script-src still allows onclick="..." until the pages have none.
            'Content-Security-Policy: ' . implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'unsafe-inline'",
                "script-src-elem 'self' 'nonce-" . PageCode::value() . "'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob:",
                "font-src 'self' data:",
                "frame-src 'self'$inteLis",
                "frame-ancestors 'self'$inteLis",
                "form-action 'self'",
                "base-uri 'self'",
            ]),
            'X-Content-Type-Options: nosniff',
            // The address of a page can hold a token or an ID
            'Referrer-Policy: same-origin',
        ];
        if ($isHttps) {
            $lines[] = 'Strict-Transport-Security: max-age=2592000';
        }
        return $lines;
    }
}

<?php

namespace Application\Service;

use Laminas\Http\Headers;

/**
 * Says whether a page of Recency sent the request. Every browser names the sender of a
 * form or a script request, and a page cannot change these headers.
 */
final class RequestOrigin
{
    public static function isOurs(Headers $headers): bool
    {
        $value = static fn (string $name): string => $headers->has($name) ? $headers->get($name)->getFieldValue() : '';

        // same-site is another app of the same organization. 'none' is the user, not a page.
        $site = $value('Sec-Fetch-Site');
        if ($site !== '') {
            return in_array($site, ['same-origin', 'none'], true);
        }
        // An older browser sends only Origin. A server such as InteLIS sends neither.
        $origin = $value('Origin');
        return $origin === '' || preg_replace('~^https?://~', '', $origin) === $value('Host');
    }
}

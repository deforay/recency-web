<?php

declare(strict_types=1);

namespace Application\Service;

use Laminas\Session\Container;

/**
 * Signs a user in from InteLIS without a password.
 *
 * Recency sends the browser to InteLIS with a random state, which only this session
 * knows. InteLIS sends it back with a code: the login ID of the signed-in user, the
 * state and the time, encrypted with a key that only the two servers can make. So a
 * code works once, in the browser that asked for it, and for two minutes.
 */
final class InteLisLink
{
    public const SECONDS = 120;

    public static function isSetUp(array $vlsm): bool
    {
        return !empty($vlsm['crosslogin'])
            && strlen((string) ($vlsm['auth-key'] ?? '')) >= 32
            && InteLisLogin::isSetUp($vlsm);
    }

    /** The InteLIS page that makes the code, with a new state. */
    public static function start(array $vlsm): string
    {
        $session = new Container('inteLisLink');
        $session->state = bin2hex(random_bytes(16));
        return rtrim($vlsm['domain'], '/') . '/users/recency-sign-in.php?state=' . $session->state;
    }

    /** The login ID in the code, or null. Each state is used once, also by a wrong code. */
    public static function loginId(array $vlsm, string $code): ?string
    {
        $session = new Container('inteLisLink');
        $state = (string) ($session->state ?? '');
        unset($session->state);
        if ($state === '' || $code === '' || !self::isSetUp($vlsm)) {
            return null;
        }
        try {
            // Not the key itself: another use of the shared key must not make a valid code
            $key = hash_hkdf('sha256', $vlsm['auth-key'], 32, 'recency-sign-in');
            $data = json_decode(CommonService::decrypt($code, $key), true);
        } catch (\Throwable) {
            return null;
        }
        $isValid = is_array($data)
            && is_string($data['state'] ?? null) && hash_equals($state, $data['state'])
            && is_int($data['time'] ?? null) && abs(time() - $data['time']) <= self::SECONDS
            && is_string($data['loginId'] ?? null) && trim($data['loginId']) !== '';
        return $isValid ? trim($data['loginId']) : null;
    }
}

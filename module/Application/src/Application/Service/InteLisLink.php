<?php

declare(strict_types=1);

namespace Application\Service;

use Laminas\Session\Container;

/**
 * Signs a user in from InteLIS, and in to InteLIS, without a password.
 *
 * The app that signs the user in starts. It sends the browser to the other app with a
 * random state, which only this session knows, and gets it back with a code: the state,
 * the time and who the user is, encrypted with a key that only the two servers can make.
 * So a code works once, in the browser that asked for it, and for two minutes.
 *
 * Recency cannot name a user to InteLIS. It hands back the pass that InteLIS gave it when
 * it checked the password, so the shared key alone opens no InteLIS account.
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

    /**
     * The user in the code, or null. Each state is used once, also by a wrong code.
     *
     * @return array{loginId: string, pass: ?string}|null
     */
    public static function user(array $vlsm, string $code): ?array
    {
        $session = new Container('inteLisLink');
        $state = (string) ($session->state ?? '');
        unset($session->state);
        if ($state === '' || $code === '' || !self::isSetUp($vlsm)) {
            return null;
        }
        try {
            $data = json_decode(CommonService::decrypt($code, self::key($vlsm, 'recency-sign-in')), true);
        } catch (\Throwable) {
            return null;
        }
        $isValid = is_array($data)
            && is_string($data['state'] ?? null) && hash_equals($state, $data['state'])
            && is_int($data['time'] ?? null) && abs(time() - $data['time']) <= self::SECONDS
            && is_string($data['loginId'] ?? null) && trim($data['loginId']) !== '';
        return $isValid
            ? ['loginId' => trim($data['loginId']), 'pass' => is_string($data['pass'] ?? null) && $data['pass'] !== '' ? $data['pass'] : null]
            : null;
    }

    /** The InteLIS page that asks for a code with inteLisAddress(). */
    public static function toInteLis(array $vlsm): string
    {
        return rtrim($vlsm['domain'], '/') . '/login/recency.php';
    }

    /** The InteLIS page that signs the user in, with a code for this state. */
    public static function inteLisAddress(array $vlsm, string $pass, string $state): string
    {
        $code = CommonService::encrypt(
            json_encode(['pass' => $pass, 'state' => $state, 'time' => time()], JSON_THROW_ON_ERROR),
            self::key($vlsm, 'intelis-sign-in')
        );
        return rtrim($vlsm['domain'], '/') . '/login/login-process.php?code=' . rawurlencode($code);
    }

    /** Not the shared key itself: another use of it must not make a valid code. */
    private static function key(array $vlsm, string $use): string
    {
        return hash_hkdf('sha256', $vlsm['auth-key'], 32, $use);
    }
}

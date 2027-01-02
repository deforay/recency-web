<?php

declare(strict_types=1);

namespace Application\Service;

/**
 * The random code of one page load. The browser runs a script block only if the
 * block carries the code (nonce="..."), so a script that somebody wrote into a
 * name or a comment does not run.
 */
final class PageCode
{
    private static ?string $value = null;

    public static function value(): string
    {
        return self::$value ??= self::ofRequest($_SERVER['HTTP_X_PAGE_CODE'] ?? null);
    }

    /**
     * A page part that the open page loads must carry the code of that page, so
     * page-code.js sends it along. Another site cannot send this header.
     */
    public static function ofRequest(mixed $sent): string
    {
        return is_string($sent) && preg_match('/^[a-f0-9]{32}$/D', $sent) ? $sent : bin2hex(random_bytes(16));
    }
}

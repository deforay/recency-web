<?php

namespace Application\Service;

use Laminas\Session\Container;

/**
 * Exports and PDFs made for one user. They hold patient data, so they stay out
 * of the public folder. Only the user who made a file can open it, in the same
 * session, at /temporary/<name>.
 */
class TempFile
{
    /** Gives the new file its name and lets the signed-in user open it. */
    public static function create(string $label, string $extension): string
    {
        $name = $label . '-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $session = new Container('tempFiles');
        $names = $session->names ?? [];
        $names[$name] = self::userId();
        $session->names = $names;
        return $name;
    }

    /** Where to write the file that create() named. */
    public static function newPath(string $name): string
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $name;
    }

    /** The path of a file the signed-in user made in this session, or null. */
    public static function path(mixed $name): ?string
    {
        $names = (new Container('tempFiles'))->names ?? [];
        if (!is_string($name) || !isset($names[$name]) || $names[$name] !== self::userId()) {
            return null;
        }
        $path = self::dir() . DIRECTORY_SEPARATOR . $name;
        return is_file($path) ? $path : null;
    }

    /** Deletes the files older than $days days, except the names in $keep. Returns how many. */
    public static function deleteOld(array $keep, int $days = 7): int
    {
        $deleted = 0;
        foreach (glob(self::dir() . DIRECTORY_SEPARATOR . '*.{pdf,xlsx}', GLOB_BRACE) ?: [] as $path) {
            if (filemtime($path) < time() - $days * 86400 && !in_array(basename($path), $keep, true) && unlink($path)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /** Sign-out keeps the session, so the next user in the same browser shares it. */
    private static function userId(): string
    {
        return (string) (new Container('credo'))->userId;
    }

    private static function dir(): string
    {
        return dirname(WEB_ROOT) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'temporary';
    }
}

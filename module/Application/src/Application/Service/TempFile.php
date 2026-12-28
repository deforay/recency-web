<?php

namespace Application\Service;

use Laminas\Session\Container;

/**
 * Exports and PDFs made for one user. They hold patient data, so they stay out
 * of the public folder. Only the session that made a file can open it, at
 * /temporary/<name>.
 */
class TempFile
{
    /** Gives the new file its name and lets this session open it. */
    public static function create(string $label, string $extension): string
    {
        $name = $label . '-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $session = new Container('tempFiles');
        $names = $session->names ?? [];
        $names[] = $name;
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

    /** The path of a file this session made, or null. */
    public static function path(mixed $name): ?string
    {
        $names = (new Container('tempFiles'))->names ?? [];
        if (!is_string($name) || !in_array($name, $names, true)) {
            return null;
        }
        $path = self::dir() . DIRECTORY_SEPARATOR . $name;
        return is_file($path) ? $path : null;
    }

    private static function dir(): string
    {
        return dirname(WEB_ROOT) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'temporary';
    }
}

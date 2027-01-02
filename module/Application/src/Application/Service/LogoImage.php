<?php

namespace Application\Service;

/** The logo that an administrator uploads. It is in a public folder, so only an image may get there. */
final class LogoImage
{
    private const EXTENSIONS = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'];

    /** Pixels on each side. A much larger image needs more memory than a request has. */
    private const MAX_SIDE = 3000;

    public static function folder(): string
    {
        return UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo_image';
    }

    /**
     * Saves one entry of $_FILES and returns its new name, or null when it is not a usable image.
     * The name and the type that the browser sends are not used: the web server runs a file
     * by its extension.
     */
    public static function save(array $file, string $folder, ?callable $move = null): ?string
    {
        $path = $file['tmp_name'] ?? '';
        $image = is_string($path) && is_file($path) ? @getimagesize($path) : false;
        $extension = $image === false || max($image[0], $image[1]) > self::MAX_SIDE ? null : self::EXTENSIONS[$image[2]] ?? null;
        // The type comes from the first bytes only. The rest can be missing.
        if ($extension !== null && @imagecreatefromstring((string) file_get_contents($path)) === false) {
            return null;
        }
        if ($extension === null) {
            return null;
        }
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $name = 'logo-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $move ??= 'move_uploaded_file';
        return $move($path, $folder . DIRECTORY_SEPARATOR . $name) ? $name : null;
    }

    /** Deletes a logo. A path in the name does not lead out of the folder. */
    public static function delete(?string $name, string $folder): void
    {
        $path = $folder . DIRECTORY_SEPARATOR . basename((string) $name);
        if (trim((string) $name) !== '' && is_file($path)) {
            unlink($path);
        }
    }
}

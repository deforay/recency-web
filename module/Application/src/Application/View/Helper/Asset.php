<?php

declare(strict_types=1);

namespace Application\View\Helper;

use Laminas\View\Helper\AbstractHelper;

/**
 * The address of a script or style file. It changes when the file changes,
 * so the browser does not use an old copy from its cache.
 */
final class Asset extends AbstractHelper
{
    public function __invoke(string $path): string
    {
        $file = dirname(__DIR__, 6) . '/public' . $path;

        return $this->getView()->basePath() . $path . (is_file($file) ? '?v=' . filemtime($file) : '');
    }
}

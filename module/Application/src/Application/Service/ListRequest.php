<?php

namespace Application\Service;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Stdlib\ParametersInterface;

/**
 * Makes the lists safe: what the browser sends for a list, and what a list sends
 * back. The list queries in Application\Model put the search, sorting and paging
 * values into SQL as they are. The browser shows each cell as HTML.
 */
final class ListRequest
{
    public static function clean(ParametersInterface $params, PlatformInterface $platform): void
    {
        foreach ($params->toArray() as $name => $value) {
            $text = is_scalar($value) ? (string) $value : '';
            if (preg_match('/^sSearch(_\d+)?$/', (string) $name)) {
                // The queries add the quotes around the text themselves
                $params->set($name, $text === '' ? '' : substr($platform->quoteValue($text), 1, -1));
            } elseif (preg_match('/^sSortDir_\d+$/', (string) $name)) {
                $params->set($name, strtolower($text) === 'desc' ? 'desc' : 'asc');
            } elseif (preg_match('/^(iSortCol_\d+|iSortingCols|iDisplayStart|iDisplayLength)$/', (string) $name)) {
                $params->set($name, (string) (int) $text);
            }
        }
    }

    /**
     * Escapes the texts of one database row for the cells of a list. Some viral
     * load results are stored as "&lt; 20" already, so an entity stays as it is.
     */
    public static function escape(iterable $row): array
    {
        $safe = [];
        foreach ($row as $name => $value) {
            $safe[$name] = is_string($value) ? self::escapeText($value) : $value;
        }
        return $safe;
    }

    /** Use this for a value that can hold a viral load result, and escapeHtml for the others. */
    public static function escapeText(?string $text): string
    {
        return htmlspecialchars($text ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }
}

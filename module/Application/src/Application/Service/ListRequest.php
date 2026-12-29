<?php

namespace Application\Service;

use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Stdlib\ParametersInterface;

/**
 * Makes the search, sorting and paging values of a list safe. The browser sends
 * them, and the list queries in Application\Model put them into SQL as they are.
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
}

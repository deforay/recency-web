<?php

declare(strict_types=1);

namespace Application\Service;

use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Session\Container;

/** Limits a query to the facilities of the signed-in user. */
final class FacilityLimit
{
    /**
     * The condition for where(). A row matches if one of the columns holds a facility
     * of the user. A user without a facility list sees every facility.
     *
     * @return list<Predicate>
     */
    public static function of(string ...$columns): array
    {
        $facilities = (new Container('credo'))->facilityMap;
        if ($facilities == null) {
            return [];
        }
        $limit = new Predicate();
        foreach ($columns as $column) {
            $limit->or->in($column, explode(',', (string) $facilities));
        }
        return [$limit];
    }
}

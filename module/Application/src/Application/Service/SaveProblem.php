<?php

namespace Application\Service;

use Laminas\Session\Container;

/**
 * Tells the user on the next page that something is not saved. A save that works shows
 * no message, because the user sees the result in the list.
 */
final class SaveProblem
{
    public static function show(string $message = 'Your changes were not saved. Try again, and contact the administrator if it happens again.'): void
    {
        $alert = new Container('alert');
        // A more exact message can be there already
        if (($alert->alertMsg ?? '') === '') {
            $alert->alertMsg = $message;
            $alert->alertType = 'err';
        }
    }
}

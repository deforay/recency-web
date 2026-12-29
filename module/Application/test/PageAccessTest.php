<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Service\PageAccess;
use Laminas\Permissions\Acl\Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageAccessTest extends TestCase
{
    private static function acl(): Acl
    {
        $acl = new Acl();
        $acl->addRole('user')->addRole('admin');
        foreach (['Recency', 'User', 'Index'] as $name) {
            $acl->addResource("Application\\Controller\\{$name}Controller");
        }
        $acl->allow('user', 'Application\Controller\RecencyController', 'index');
        $acl->deny('user', 'Application\Controller\UserController', 'edit');
        $acl->allow('admin', 'Application\Controller\UserController', ['edit', 'edit-profile']);
        return $acl;
    }

    #[DataProvider('requests')]
    public function testARoleCallsOnlyWhatItsPagesUse(?string $role, string $controller, string $action, bool $allowed): void
    {
        self::assertSame($allowed, PageAccess::isAllowed(self::acl(), $role, $controller, $action));
    }

    public static function requests(): array
    {
        $c = fn (string $name) => "Application\\Controller\\{$name}Controller";
        return [
            'own page' => ['user', $c('Recency'), 'index', true],
            'denied page' => ['user', $c('User'), 'edit', false],
            'page that is not listed for the role' => ['user', $c('User'), 'edit-profile', false],
            'other spelling of a denied page' => ['user', $c('User'), 'editProfile', false],
            'other spelling of an allowed page' => ['admin', $c('User'), 'editProfile', true],
            'capital letters' => ['user', $c('User'), 'EDIT', false],
            'helper of an allowed page' => ['user', $c('Recency'), 'map-manage-columns', true],
            'helper of a denied page' => ['user', $c('Recency'), 'get-final-outcome-chart', false],
            'helper, other spelling' => ['admin', $c('User'), 'userLoginHistory', true],
            'shared lookup' => ['user', $c('Common'), 'get-province', true],
            'name check of an allowed form' => ['admin', $c('Common'), 'index', true],
            'name check without a form' => ['user', $c('Common'), 'index', false],
            'action that nothing lists' => ['admin', $c('Cron'), 'send-mail', false],
            'API' => ['admin', 'Api\Controller\RecencyController', 'index', false],
            'no role' => [null, $c('Common'), 'get-province', false],
            'role that no longer exists' => ['gone', $c('Recency'), 'index', false],
        ];
    }
}

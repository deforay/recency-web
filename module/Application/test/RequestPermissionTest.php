<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Module;
use Laminas\Db\Adapter\Adapter;
use Laminas\Http\PhpEnvironment\Request;
use Laminas\Http\PhpEnvironment\Response;
use Laminas\Mvc\Application;
use Laminas\Mvc\MvcEvent;
use Laminas\Permissions\Acl\Acl;
use Laminas\Router\RouteMatch;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Session\Container;
use Laminas\View\Model\ViewModel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The check that every request passes in Module::preSetter(), with a background request. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RequestPermissionTest extends TestCase
{
    private function answer(?string $role, string $controller, string $action): ?int
    {
        require_once __DIR__ . '/../Module.php';
        $session = new Container('credo');
        $session->userId = $role === null ? null : '1';
        $session->roleCode = $role;

        $acl = new Acl();
        $acl->addRole('user')->addResource('Application\Controller\UserController')->addResource('Application\Controller\RecencyController');
        $acl->allow('user', 'Application\Controller\RecencyController', 'index');
        $services = new ServiceManager(['services' => [
            'AppAcl' => $acl,
            'Laminas\Db\Adapter\Adapter' => new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']),
        ]]);

        $request = new Request();
        $request->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $event = new MvcEvent();
        $event->setRequest($request)->setResponse(new Response())->setViewModel(new ViewModel());
        $event->setRouteMatch(new RouteMatch(['controller' => "Application\\Controller\\{$controller}Controller", 'action' => $action]));
        $application = $this->createStub(Application::class);
        $application->method('getServiceManager')->willReturn($services);
        $application->method('getMvcEvent')->willReturn($event);
        $event->setApplication($application);

        // null: the request goes on to the controller
        return (new Module())->preSetter($event)?->getStatusCode();
    }

    public function testABackgroundRequestNeedsThePermission(): void
    {
        self::assertSame(403, $this->answer('user', 'User', 'add'));
        self::assertNull($this->answer('user', 'Recency', 'index'));
        self::assertNull($this->answer('user', 'Recency', 'map-manage-columns'));
        self::assertSame(401, $this->answer(null, 'Recency', 'index'));
    }
}

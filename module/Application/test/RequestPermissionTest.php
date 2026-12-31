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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The check that every request passes in Module::preSetter(), with a background request. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RequestPermissionTest extends TestCase
{
    private function answer(?string $role, string $controller, string $action, array $headers = [], string $method = 'GET'): ?int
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
        $request->setMethod($method)->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest')->addHeaders($headers);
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

    #[DataProvider('senders')]
    public function testOnlyOurOwnPagesCanSendData(array $headers, bool $isAllowed): void
    {
        $headers += ['Host' => 'recency.example.org'];
        self::assertSame($isAllowed ? null : 403, $this->answer('user', 'Recency', 'index', $headers, 'POST'));
        self::assertSame($isAllowed ? null : 403, $this->answer(null, 'Login', 'index', $headers, 'POST'));
        self::assertNull($this->answer('user', 'Recency', 'index', $headers), 'a link from another site still opens');
    }

    public static function senders(): array
    {
        return [
            'our page' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://recency.example.org'], true],
            'another site' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://other.example'], false],
            'another app of the organization' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://intelis.example.org'], false],
            'our page in an older browser' => [['Origin' => 'https://recency.example.org'], true],
            'our page on a port' => [['Origin' => 'http://127.0.0.1:8099', 'Host' => '127.0.0.1:8099'], true],
            'another site in an older browser' => [['Origin' => 'https://recency.example.org.other.example'], false],
            'a page that hides its address' => [['Origin' => 'null'], false],
            'only Sec-Fetch-Site, our page' => [['Sec-Fetch-Site' => 'same-origin'], true],
            'only Sec-Fetch-Site, another app' => [['Sec-Fetch-Site' => 'same-site'], false],
            'only Sec-Fetch-Site, another site' => [['Sec-Fetch-Site' => 'cross-site'], false],
            'the InteLIS server' => [[], true],
        ];
    }
}

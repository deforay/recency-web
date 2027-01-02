<?php

namespace Application;


use Laminas\Http\Request;
use Laminas\Mvc\MvcEvent;
use Application\Model\Acl;
use Application\Service\Logger;
use Laminas\View\Model\ViewModel;
use Laminas\Http\Response;
use Laminas\Session\Container;
use Application\Model\CityTable;
use Application\Model\RoleTable;
use Application\Model\UserTable;
use Application\Model\RecencyTable;
use Application\Model\DistrictTable;
use Application\Model\EventLogTable;
use Application\Model\ProvinceTable;
use Application\Model\SettingsTable;
use Application\Model\TempMailTable;
use Application\Service\CityService;
use Application\Service\RoleService;
use Application\Service\UserService;
use Laminas\Mvc\ModuleRouteListener;
use Application\Model\ManifestsTable;
use Application\Model\ResourcesTable;
use Application\Model\FacilitiesTable;
use Application\Service\CommonService;
use Application\Service\ListRequest;
use Application\Service\PageAccess;
use Application\Service\RequestOrigin;
use Application\Service\SecurityHeaders;
use Application\Model\SampleTypesTable;
use Application\Service\RecencyService;
use Application\Model\AuditRecencyTable;
use Application\Model\GlobalConfigTable;

use Application\Model\QualityCheckTable;
use Application\Model\SystemAlertsTable;

// Models
use Application\Service\DistrictService;
use Application\Service\ProvinceService;
use Application\Service\SettingsService;
use Application\Service\ManifestsService;
use Application\View\Helper\CustomConfig;
use Application\View\Helper\GlobalConfig;
use Application\Controller\CityController;
use Application\Controller\CronController;
use Application\Controller\UserController;
use Application\Service\FacilitiesService;
use Application\Controller\IndexController;
use Application\Controller\LoginController;
use Application\Controller\RolesController;
use Application\Model\RiskPopulationsTable;

use Application\Model\UserFacilityMapTable;
use Application\Service\SampleTypesService;
use Application\View\Helper\UserCrossLogin;
use Application\Controller\CommonController;
use Application\Controller\VlDataController;
use Application\Model\ManageColumnsMapTable;
use Application\Model\SettingsQcSampleTable;
use Application\Model\TrackApiRequestsTable;
use Application\Model\UserLoginHistoryTable;
use Application\Service\GlobalConfigService;
use Application\Service\QualityCheckService;
use Application\Controller\CaptchaController;
use Application\Controller\TemporaryFileController;
// Service

use Application\Controller\RecencyController;
use Application\Controller\ReportsController;
use Application\Controller\DistrictController;
use Application\Controller\ProvinceController;
use Application\Controller\SettingsController;
use Application\Controller\ManifestsController;
use Application\Model\RecencyChangeTrailsTable;
use Application\Model\TestingFacilityTypeTable;
use Application\Service\RiskPopulationsService;
use Application\Controller\FacilitiesController;
use Application\Controller\MonitoringController;
use Application\Controller\GlobalConfigController;
use Application\Controller\PrintResultsController;
use Application\Controller\QualityCheckController;

use Laminas\ModuleManager\Feature\ConfigProviderInterface;


class Module implements ConfigProviderInterface
{
    public function onBootstrap(MvcEvent $e)
    {
        /** @var $application Application */
        $application = $e->getApplication();

        $eventManager        = $application->getEventManager();

        $moduleRouteListener = new ModuleRouteListener();
        $moduleRouteListener->attach($eventManager);

        //no need to call presetter if request is from CLI
        if (php_sapi_name() != 'cli') {
            $config = $application->getServiceManager()->get('Config');
            foreach (SecurityHeaders::lines((string) ($config['vlsm']['domain'] ?? ''), ($_SERVER['HTTPS'] ?? 'off') !== 'off') as $line) {
                header($line);
            }
            $eventManager->attach('dispatch', function (MvcEvent $e) {
                return $this->preSetter($e);
            }, 100);
        }

        // Error pages use layout/error, which needs no session or database. Each
        // exception goes to data/logs with a reference code, and the page shows
        // the same code, so an admin can find the trace without showing it to users.
        $serviceManager = $application->getServiceManager();
        $prepareErrorPage = function (MvcEvent $event) use ($serviceManager): void {
            if (!$event->getResult() instanceof ViewModel) {
                return;
            }
            $layout = $event->getViewModel();
            $layout->setTemplate('layout/error');
            $layout->setVariable('statusCode', $event->getResponse()->getStatusCode());

            $exception = $event->getParam('exception');
            if ($exception instanceof \Throwable) {
                $reference = strtoupper(bin2hex(random_bytes(4)));
                $layout->setVariable('reference', $reference);
                try {
                    $request = $event->getRequest();
                    $serviceManager->get('Logger')->logException($exception, sprintf(
                        'Reference %s [%s] %s',
                        $reference,
                        $event->getName(),
                        method_exists($request, 'getUriString') ? $request->getUriString() : ''
                    ));
                } catch (\Throwable $t) {
                    @error_log('Error page logging failed: ' . $t->getMessage());
                }
            }
        };
        // After the exception and not-found strategies (priority 1) build the error view
        $eventManager->attach(MvcEvent::EVENT_DISPATCH_ERROR, $prepareErrorPage, -100);
        $eventManager->attach(MvcEvent::EVENT_RENDER_ERROR, $prepareErrorPage, -100);
    }



    public function preSetter(MvcEvent $e)
    {

        /** @var $application Application */
        $application = $e->getApplication();
        /** @var Request $request */
        $request = $e->getRequest();
        foreach ([$request->getPost(), $request->getQuery()] as $params) {
            ListRequest::clean($params, $application->getServiceManager()->get('Laminas\Db\Adapter\Adapter')->getPlatform());
        }



        $controller = (string) $e->getRouteMatch()->getParam('controller');
        $isAjax = $request->isXmlHttpRequest();

        // A form or script on another site must not change data in the name of the user
        if (!$request->isGet() && !$request->isHead() && !RequestOrigin::isOurs($request->getHeaders())) {
            return $this->refuse($e, $isAjax);
        }

        // Every request needs a signed-in user except the sign-in pages. AJAX
        // requests and /api/* used to skip this check, so anyone sending the
        // X-Requested-With header could read any page or API without signing in.
        // VLSM sends password changes to /api/update-password from its server,
        // without a session. That endpoint checks the caller's address and the
        // token itself, so it skips the session check.
        if (
            $controller != 'Application\Controller\LoginController' &&
            $controller != 'Application\Controller\CaptchaController' &&
            $controller != 'Api\Controller\UpdatePasswordController'
        ) {
            $session = new Container('credo');
            if ($isAjax && empty($session->userId)) {
                $response = $e->getResponse();
                $response->setStatusCode(401);
                return $response;
            }
            if (!empty($session->userId) && $controller == 'Application\Controller\TemporaryFileController') {
                // The controller opens only files this session made
                return;
            }
            if (empty($session) || empty($session->userId)) {
                $url = $e->getRouter()->assemble(array(), array('name' => 'login'));
                /** @var Response $response */
                $response = $e->getResponse();
                $response->getHeaders()->addHeaderLine('Location', $url);
                $response->setStatusCode(302);
                $response->sendHeaders();

                // To avoid additional processing
                // we can attach a listener for Event Route with a high priority
                $stopCallBack = function ($event) use ($response) {
                    $event->stopPropagation();
                    return $response;
                };
                //Attach the "break" as a listener with a high priority
                $application->getEventManager()->attach(MvcEvent::EVENT_ROUTE, $stopCallBack, -10000);
                return $response;
            } else {
                $diContainer = $application->getServiceManager();
                $viewModel = $application->getMvcEvent()->getViewModel();
                $acl = $diContainer->get('AppAcl');
                $viewModel->acl = $acl;
                $session->acl = serialize($acl);

                $params = $e->getRouteMatch()->getParams();
                $resource = $params['controller'];
                $privilege = $params['action'];

                $role = $session->roleCode;


                if (!PageAccess::isAllowed($acl, $role, $resource, $privilege)) {
                    return $this->refuse($e, $isAjax);
                }
            }
        }
    }

    /** Answers 403: a page for the browser, or only the status for a background request */
    private function refuse(MvcEvent $e, bool $isAjax): Response
    {
        if ($isAjax) {
            $response = $e->getResponse();
            $response->setStatusCode(403);
            return $response;
        }

        /** @var Response $response */
        $response = $e->getResponse();
        $response->setStatusCode(403);
        $response->setContent($this->renderErrorPage($e, 403, 'error/403'));
        $response->sendHeaders();

        // To avoid additional processing
        // we can attach a listener for Event Route with a high priority
        $stopCallBack = function ($event) use ($response) {
            $event->stopPropagation();
            return $response;
        };
        //Attach the "break" as a listener with a high priority
        $e->getApplication()->getEventManager()->attach(MvcEvent::EVENT_ROUTE, $stopCallBack, -10000);
        return $response;
    }

    /**
     * Render an error view inside layout/error, for a response sent before dispatch
     */
    private function renderErrorPage(MvcEvent $e, int $statusCode, string $template): string
    {
        $renderer = $e->getApplication()->getServiceManager()->get('ViewRenderer');
        $content = new ViewModel();
        $content->setTemplate($template);
        $layout = $e->getViewModel();
        $layout->setTemplate('layout/error');
        $layout->setVariable('statusCode', $statusCode);
        $layout->setVariable('content', $renderer->render($content));
        return $renderer->render($layout);
    }

    public function getServiceConfig()
    {
        return array(
            'factories' => array(
                'Logger' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new Logger();
                    }
                },
                'UserTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new UserTable($dbAdapter);
                    }
                },
                'UserLoginHistoryTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new UserLoginHistoryTable($dbAdapter);
                    }
                },
                'FacilitiesTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new FacilitiesTable($dbAdapter);
                    }
                },
                'RoleTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new RoleTable($dbAdapter);
                    }
                },
                'RecencyTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new RecencyTable($dbAdapter);
                    }
                },
                'RiskPopulationsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new RiskPopulationsTable($dbAdapter);
                    }
                },
                'GlobalConfigTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new GlobalConfigTable($dbAdapter);
                    }
                },
                'UserFacilityMapTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new UserFacilityMapTable($dbAdapter);
                    }
                },
                'ProvinceTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new ProvinceTable($dbAdapter);
                    }
                },
                'DistrictTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new DistrictTable($dbAdapter);
                    }
                },
                'CityTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new CityTable($dbAdapter);
                    }
                },
                'QualityCheckTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new QualityCheckTable($dbAdapter);
                    }
                },
                'TempMailTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new TempMailTable($dbAdapter);
                    }
                },
                'TestingFacilityTypeTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new TestingFacilityTypeTable($dbAdapter);
                    }
                },
                'RecencyChangeTrailsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new RecencyChangeTrailsTable($dbAdapter);
                    }
                },
                'ManageColumnsMapTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new ManageColumnsMapTable($dbAdapter);
                    }
                },
                'SettingsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new SettingsTable($dbAdapter);
                    }
                },
                'SettingsQcSampleTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new SettingsQcSampleTable($dbAdapter);
                    }
                },
                'EventLogTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new EventLogTable($dbAdapter);
                    }
                },
                'ManifestsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new ManifestsTable($dbAdapter);
                    }
                },
                'AuditRecencyTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new AuditRecencyTable($dbAdapter);
                    }
                },
                'ResourcesTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new ResourcesTable($dbAdapter);
                    }
                },
                'AppAcl'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $resourcesTable = $diContainer->get('ResourcesTable');
                        $rolesTable = $diContainer->get('RoleTable');
                        return new Acl($resourcesTable->fetchAllResourceMap(), $rolesTable->fetchRoleAllDetails());
                    }
                },
                'SampleTypesTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new SampleTypesTable($dbAdapter);
                    }
                },
                'SystemAlertsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new SystemAlertsTable($dbAdapter);
                    }
                },
                'TrackApiRequestsTable'  => new class
                {
                    public function __invoke($diContainer)
                    {
                        $dbAdapter = $diContainer->get('Laminas\Db\Adapter\Adapter');
                        return new TrackApiRequestsTable($dbAdapter);
                    }
                },
                //service


                'CommonService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new CommonService($diContainer);
                    }
                },
                'UserService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new UserService($diContainer);
                    }
                },
                'FacilitiesService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new FacilitiesService($diContainer);
                    }
                },
                'RecencyService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new RecencyService($diContainer);
                    }
                },
                'RiskPopulationsService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new RiskPopulationsService($diContainer);
                    }
                },
                'GlobalConfigService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new GlobalConfigService($diContainer);
                    }
                },
                'QualityCheckService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new QualityCheckService($diContainer);
                    }
                },
                'SettingsService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new SettingsService($diContainer);
                    }
                },
                'ProvinceService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new ProvinceService($diContainer);
                    }
                },
                'DistrictService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new DistrictService($diContainer);
                    }
                },
                'CityService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new CityService($diContainer);
                    }
                },
                'ManifestsService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new ManifestsService($diContainer);
                    }
                },
                'RoleService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new RoleService($diContainer);
                    }
                },
                'SampleTypesService' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new SampleTypesService($diContainer);
                    }
                }

            )
        );
    }
    public function getViewHelperConfig()
    {
        return array(
            'invokables' => array(
                'asset' => \Application\View\Helper\Asset::class,
                'pageCode' => \Application\View\Helper\PageCode::class,
            ),
            'factories' => array(
                'GlobalConfig'         => new class
                {
                    public function __invoke($diContainer)
                    {
                        $globalTable = $diContainer->get('GlobalConfigTable');
                        return new GlobalConfig($globalTable);
                    }
                },
                'UserCrossLogin'         => new class
                {
                    public function __invoke($diContainer)
                    {
                        $userTable = $diContainer->get('UserTable');
                        return new UserCrossLogin($userTable);
                    }
                },
                'CustomConfig'         => new class
                {
                    public function __invoke($diContainer)
                    {
                        $configResult = $diContainer->get('Config');
                        return new CustomConfig($configResult);
                    }
                }
            ),
        );
    }


    public function getControllerConfig()
    {
        return array(
            'factories' => array(
                'Application\Controller\LoginController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $userService = $diContainer->get('UserService');
                        return new LoginController($userService);
                    }
                },
                'Application\Controller\CaptchaController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $commonService = $diContainer->get('CommonService');
                        return new CaptchaController($commonService);
                    }
                },
                'Application\Controller\TemporaryFileController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        return new TemporaryFileController();
                    }
                },
                'Application\Controller\CommonController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $commonService = $diContainer->get('CommonService');
                        return new CommonController($commonService);
                    }
                },
                'Application\Controller\RecencyController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $settingsService = $diContainer->get('SettingsService');
                        $sampleTypesService = $diContainer->get('SampleTypesService');
                        return new RecencyController($recencyService, $facilitiesService, $globalConfigService, $settingsService, $sampleTypesService);
                    }
                },
                'Application\Controller\UserController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $userService = $diContainer->get('UserService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        return new UserController($userService, $globalConfigService);
                    }
                },
                'Application\Controller\FacilitiesController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $userService = $diContainer->get('UserService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        return new FacilitiesController($facilitiesService, $userService, $globalConfigService);
                    }
                },
                'Application\Controller\GlobalConfigController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        return new GlobalConfigController($globalConfigService);
                    }
                },
                'Application\Controller\SettingsController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $settingsService = $diContainer->get('SettingsService');
                        return new SettingsController($settingsService);
                    }
                },
                'Application\Controller\PrintResultsController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        return new PrintResultsController($recencyService);
                    }
                },
                'Application\Controller\CronController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $commonService = $diContainer->get('CommonService');
                        return new CronController($recencyService, $commonService);
                    }
                },
                'Application\Controller\ProvinceController' => new class
                {
                    public function __invoke($diContainer)
                    {

                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $provinceService = $diContainer->get('ProvinceService');
                        return new ProvinceController($provinceService, $globalConfigService);
                    }
                },
                'Application\Controller\DistrictController' => new class
                {
                    public function __invoke($diContainer)
                    {

                        $districtService = $diContainer->get('DistrictService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $provinceService = $diContainer->get('ProvinceService');
                        return new DistrictController($districtService, $provinceService, $globalConfigService);
                    }
                },
                'Application\Controller\CityController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $cityService = $diContainer->get('CityService');
                        $districtService = $diContainer->get('DistrictService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        return new CityController($cityService, $districtService, $globalConfigService);
                    }
                },
                'Application\Controller\QualityCheckController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $qualityCheckService = $diContainer->get('QualityCheckService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $settingsService = $diContainer->get('SettingsService');
                        return new QualityCheckController($qualityCheckService, $facilitiesService, $settingsService);
                    }
                },
                'Application\Controller\ManifestsController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $manifestsService = $diContainer->get('ManifestsService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $commonService = $diContainer->get('CommonService');
                        return new ManifestsController($manifestsService, $recencyService, $facilitiesService, $globalConfigService, $commonService);
                    }
                },
                'Application\Controller\IndexController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        return new IndexController($recencyService, $facilitiesService, $globalConfigService);
                    }
                },
                'Application\Controller\VlDataController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $qualityCheckService = $diContainer->get('QualityCheckService');
                        return new VlDataController($recencyService, $facilitiesService, $globalConfigService, $qualityCheckService);
                    }
                },
                'Application\Controller\MonitoringController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $userService = $diContainer->get('UserService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        return new MonitoringController($userService, $globalConfigService, $facilitiesService);
                    }
                },
                'Application\Controller\RolesController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $roleService = $diContainer->get('RoleService');
                        return new RolesController($roleService);
                    }
                },
                'Application\Controller\ReportsController' => new class
                {
                    public function __invoke($diContainer)
                    {
                        $recencyService = $diContainer->get('RecencyService');
                        $facilitiesService = $diContainer->get('FacilitiesService');
                        $globalConfigService = $diContainer->get('GlobalConfigService');
                        $qualityCheckService = $diContainer->get('QualityCheckService');
                        return new ReportsController($recencyService, $facilitiesService, $globalConfigService, $qualityCheckService);
                    }
                },
            ),
        );
    }

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function getAutoloaderConfig()
    {
        return array(
            'Laminas\Loader\StandardAutoloader' => array(
                'namespaces' => array(
                    __NAMESPACE__ => __DIR__ . '/src/' . __NAMESPACE__,
                ),
            ),
        );
    }
}

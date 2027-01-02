<?php

namespace Application\Controller;

use Laminas\Http\Request;
use Laminas\Session\Container;
use Laminas\View\Model\ViewModel;
use Application\Service\UserService;
use Laminas\Mvc\Controller\AbstractActionController;

class LoginController extends AbstractActionController
{
    public ?UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function indexAction()
    {
        $logincontainer = new Container('credo');
        /** @var Request $request */
        $request = $this->getRequest();

        if ($request->isPost()) {
            $params = $request->getPost();
            $redirectUrl = $this->userService->loginProcess($params);
        } elseif ($request->getQuery('u', '') != '' && $request->getQuery('t', '') != '') {
            // Cross-login from InteLIS. The token is encrypted with the shared
            // crosslogin-salt key, so loginProcessDetails lets it in without a captcha.
            // Any other query string used to mark the captcha as solved.
            // The user signed in to InteLIS may not be the one signed in here.
            // Sign out first, so a failed cross-login shows the login page
            // instead of the previous user's session.
            $logincontainer->getManager()->getStorage()->clear('credo');
            $redirectUrl = $this->userService->loginProcess($request->getQuery());
            return $this->redirect()->toRoute($redirectUrl);
        }
        /* Cross login credential check end*/
        if (!empty($logincontainer->userId)) {
            //$alertContainer = new Container('alert');
            return $this->redirect()->toRoute("recency");
        } else {
            if ($request->isPost()) {
                // A failed sign-in shows the login page again, with the reason in the alert
                $this->getResponse()->setStatusCode(401);
            }
            $viewModel = new ViewModel();
            $viewModel->setTerminal(true);
            return $viewModel;
        }
    }

    /** InteLIS links here. Without a code, this asks InteLIS for one. */
    public function intelisAction()
    {
        /** @var Request $request */
        $request = $this->getRequest();
        $code = $request->getQuery('code');
        if ($code === null) {
            $address = $this->userService->inteLisLinkAddress();
            return $address === null ? $this->redirect()->toRoute('login') : $this->redirect()->toUrl($address);
        }
        // The user of InteLIS may not be the one signed in here
        (new Container('credo'))->getManager()->getStorage()->clear('credo');
        return $this->redirect()->toRoute($this->userService->signInFromInteLis(is_string($code) ? $code : ''));
    }

    /** InteLIS sends the browser here for a code, after the user opened the InteLIS link. */
    public function toIntelisAction()
    {
        /** @var Request $request */
        $request = $this->getRequest();
        if (empty((new Container('credo'))->userId)) {
            return $this->redirect()->toRoute('login');
        }
        $state = $request->getQuery('state');
        return $this->redirect()->toUrl($this->userService->toInteLisAddress(is_string($state) ? $state : ''));
    }

    public function logoutAction()
    {
        $logincontainer = new Container('credo');
        $logincontainer->roleId = "";
        $logincontainer->roleCode = "";

        $logincontainer->getManager()->getStorage()->clear('credo');
        // A sign-in from InteLIS that the user started but did not finish
        $logincontainer->getManager()->getStorage()->clear('inteLisLink');
        return $this->redirect()->toRoute("login");
    }
}

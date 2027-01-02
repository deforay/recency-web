<?php

namespace Application\Service;

use Exception;
use Laminas\Db\Sql\Sql;
use Laminas\Session\Container;

class UserService
{

    public $sm = null;

    public function __construct($sm = null)
    {
        $this->sm = $sm;
    }

    public function getServiceManager()
    {
        return $this->sm;
    }

    /** The address in InteLIS that signs the user in here, or null when the link is off. */
    public function inteLisLinkAddress(): ?string
    {
        $vlsm = $this->sm->get('Config')['vlsm'] ?? [];
        return InteLisLink::isSetUp($vlsm) ? InteLisLink::start($vlsm) : null;
    }

    public function signInFromInteLis(string $code): string
    {
        $config = $this->sm->get('Config');
        $user = InteLisLink::user($config['vlsm'] ?? [], $code);
        return $this->sm->get('UserTable')->signInFromInteLis($user['loginId'] ?? null, $config, $user['pass'] ?? null);
    }

    /** The address in InteLIS that signs in the user of this session. */
    public function toInteLisAddress(string $state): string
    {
        $vlsm = $this->sm->get('Config')['vlsm'] ?? [];
        $pass = (string) (new Container('credo'))->inteLisPass;
        if ($pass === '' || !InteLisLink::isSetUp($vlsm) || preg_match('/^[0-9a-f]{32}$/D', $state) !== 1) {
            return rtrim((string) ($vlsm['domain'] ?? ''), '/') . '/';
        }
        // Signing out of Recency then signs out of InteLIS too
        $crossLogin = new Container('crossLogin');
        $crossLogin->logged = true;
        return InteLisLink::inteLisAddress($vlsm, $pass, $state);
    }

    public function loginProcess($params)
    {
        $userDb = $this->sm->get('UserTable');
        $configResult = $this->sm->get('Config');
        return $userDb->loginProcessDetails($params, $configResult);
    }

    public function getUserDetails($params)
    {
        $userDb = $this->sm->get('UserTable');
        $acl = $this->sm->get('AppAcl');
        return $userDb->fetchUserDetails($params, $acl);
    }

    public function getAllUserDetails()
    {
        $userDb = $this->sm->get('UserTable');
        return $userDb->fetchAllUserDetails();
    }

    public function addUserDetails($params)
    {
        $adapter = $this->sm->get('Laminas\Db\Adapter\Adapter')->getDriver()->getConnection();
        $adapter->beginTransaction();
        try {
            $userDb = $this->sm->get('UserTable');
            $result = $userDb->addUserDetails($params);
            if ($result > 0) {
                $adapter->commit();

                // Add Event log
                $subject                = $result;
                $eventType              = 'User details-add';
                $action                 = 'Added  User details for User id ' . $result;
                $resourceName           = 'User  Details ';
                $eventLogDb             = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                // End Event log
            } else {
                SaveProblem::show();
            }
        } catch (Exception $exc) {
            $adapter->rollBack();
            SaveProblem::show();
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getUserDetailsById($userId)
    {
        $userDb = $this->sm->get('UserTable');
        return $userDb->fetchUserDetailsById($userId);
    }

    public function updateUserDetails($params)
    {
        $adapter = $this->sm->get('Laminas\Db\Adapter\Adapter')->getDriver()->getConnection();
        $adapter->beginTransaction();
        try {
            $userDb = $this->sm->get('UserTable');
            $configResult = $this->sm->get('Config');
            $result = $userDb->updateUserDetails($params, $configResult);
            if ($result > 0) {
                $adapter->commit();
                // Add Event log
                $subject                = $result;
                $eventType              = 'User details-edit';
                $action                 = 'Edited  User details for User id ' . $result;
                $resourceName           = 'User  Details ';
                $eventLogDb             = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                // End Event log
            } else {
                SaveProblem::show();
            }
        } catch (Exception $exc) {
            $adapter->rollBack();
            SaveProblem::show();
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getRoleAllDetails()
    {
        $roleDb = $this->sm->get('RoleTable');
        return $roleDb->fetchRoleAllDetails();
    }

    public function updatePasswordAPI($params)
    {
        $userDb = $this->sm->get('UserTable');
        $configResult = $this->sm->get('Config');
        return $userDb->updatePasswordFromVLSMAPI($params, $configResult);
    }
    public function updateProfile($params)
    {
        $adapter = $this->sm->get('Laminas\Db\Adapter\Adapter')->getDriver()->getConnection();
        $adapter->beginTransaction();
        try {
            $userDb = $this->sm->get('UserTable');
            $configResult = $this->sm->get('Config');
            $result = $userDb->updateProfile($params, $configResult);
            if ($result > 0) {
                $adapter->commit();
                // Add Event log
                $subject                = $result;
                $eventType              = 'Profile details-edit';
                $action                 = 'Edited  Profile details for Profile id ' . base64_decode($params['userId']);
                $resourceName           = 'Profile  Details ';
                $eventLogDb             = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                // End Event log
            }
        } catch (Exception $exc) {
            $adapter->rollBack();
            SaveProblem::show();
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getLoginHistoryDetails($params)
    {
        $userHistoryDb = $this->sm->get('UserLoginHistoryTable');
        return $userHistoryDb->fetchUserLoginHistoryDetails($params);
    }

    public function getAuditRecencyDetails($params)
    {
        $auditRecencyDb = $this->sm->get('AuditRecencyTable');
        return $auditRecencyDb->getAuditRecencyDetails($params);
    }

    public function getUserActivityLogDetails($params)
    {
        $eventLogDb = $this->sm->get('EventLogTable');
        return $eventLogDb->getRecentActivities($params);
    }

    public function getEventType()
    {
        $eventLogDb = $this->sm->get('EventLogTable');
        return $eventLogDb->getEventType();
    }

    public function getAlertType()
    {
        $systmeAlertsDb = $this->sm->get('SystemAlertsTable');
        return $systmeAlertsDb->getAlertType();
    }

    public function getAllAlertsDetails($params)
    {
        $systmeAlertsDb = $this->sm->get('SystemAlertsTable');
        return $systmeAlertsDb->fetchAllAlertsDetails($params);
    }
    public function UpdateAlertStatus($params)
    {
        $systmeAlertsDb = $this->sm->get('SystemAlertsTable');
        return $systmeAlertsDb->UpdateAlertStatus($params);
    }

    public function getAllTrackApiDetails($params)
    {
        $trackapiDb = $this->sm->get('TrackApiRequestsTable');
        return $trackapiDb->fetchAllTrackApiDetails($params);
    }

    public function getApiParamsDetails($params)
    {
        $trackapiDb = $this->sm->get('TrackApiRequestsTable');
        return $trackapiDb->fetchApiParamsDetails($params);
    }
}

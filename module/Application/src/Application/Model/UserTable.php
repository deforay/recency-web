<?php

namespace Application\Model;

use Application\Service\ListRequest;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Expression;
use Laminas\Session\Container;
use Laminas\Db\Adapter\Adapter;
use Application\Service\CommonService;
use Application\Service\InteLisLogin;
use Application\Service\SignInLimit;
use Laminas\Db\TableGateway\AbstractTableGateway;
use Application\Service\FacilityLimit;

class UserTable extends AbstractTableGateway
{

    /** How long the last InteLIS password still works while InteLIS cannot be reached. */
    private const OFFLINE_DAYS = 7;
    /** An admin moved the user back to Recency, so the user stays there. */
    private const NEVER_ASK = 'never';
    private const LOCKED = 'Too many failed sign-ins. Try again in 15 minutes.';
    private const NO_OFFLINE_PASSWORD = ['intelis_password' => null, 'intelis_verified_at' => null];

    protected $table = 'users';
    protected $adapter;
    private ?InteLisLogin $inteLis;

    public function __construct(Adapter $adapter, ?InteLisLogin $inteLis = null)
    {
        $this->adapter = $adapter;
        $this->inteLis = $inteLis;
    }

    public function fetchLoginUserDetials()
    {
        $logincontainer = new Container('credo');
        return $this->select(array('user_id' => $logincontainer->userId))->current();
    }

    /**
     * Checks a password in InteLIS or in Recency, as password_source says.
     * Returns null when it is right, or the message for the user.
     */
    private function passwordError($userRow, string $login, string $password, array $configResult): ?string
    {
        $limit = new SignInLimit($this->adapter, $login);
        if (!$limit->start()) {
            return self::LOCKED;
        }
        $error = $this->checkPassword($userRow, $password, $configResult, $limit);
        if ($error === null) {
            $limit->clear();
        }
        return $error;
    }

    private function checkPassword($userRow, string $password, array $configResult, SignInLimit $limit): ?string
    {
        $wrong = 'The email address or password is incorrect.';
        if (!$userRow) {
            return $wrong;
        }
        $user = ['user_id' => $userRow['user_id']];
        $newHash = fn () => (new CommonService())->passwordHash($password);

        if ($userRow['password_source'] === 'intelis') {
            // InteLIS counts failed attempts, so do not ask for a user who cannot sign in here
            if ($userRow['status'] !== 'active') {
                return $wrong;
            }
            $inteLis = $this->inteLis ?? new InteLisLogin($configResult['vlsm'] ?? []);
            $answer = $inteLis->check(trim($userRow['email']), $password);
            $isLastPassword = password_verify($password, (string) $userRow['intelis_password']);
            // InteLIS no longer accepts the last password, so it must not work offline
            if ($answer === InteLisLogin::RESET || ($answer === InteLisLogin::WRONG && $isLastPassword)) {
                $this->update(self::NO_OFFLINE_PASSWORD, $user);
            }
            switch ($answer) {
                case InteLisLogin::VERIFIED:
                    // Not if an admin changed the login or the rights while InteLIS answered
                    return $this->update(
                        ['intelis_password' => $newHash(), 'intelis_verified_at' => date('Y-m-d H:i:s')],
                        $user + [
                            'email' => $userRow['email'],
                            'role_id' => $userRow['role_id'],
                            'web_access' => $userRow['web_access'],
                            'password_source' => 'intelis',
                            'status' => 'active',
                        ]
                    ) > 0 ? null : $wrong;
                case InteLisLogin::LOCKED:
                    $limit->takeBack();
                    return self::LOCKED;
                case InteLisLogin::RESET:
                    $limit->takeBack();
                    return 'Sign in to InteLIS and set a new password first. Then sign in here with it.';
                case InteLisLogin::BUSY:
                    $limit->takeBack();
                    return 'Too many sign-ins at the moment. Try again in a minute.';
                case InteLisLogin::UNAVAILABLE:
                    $recent = date('Y-m-d H:i:s', strtotime('-' . self::OFFLINE_DAYS . ' days'));
                    $worksOffline = (string) $userRow['intelis_verified_at'] >= $recent;
                    if (!$worksOffline) {
                        $limit->takeBack(); // No password works now, so this was no guess
                    }
                    return $isLastPassword && $worksOffline ? null : 'InteLIS cannot be reached to check your password. Try again later.';
                default:
                    return $wrong;
            }
        }

        $saved = (string) $userRow['server_password'];
        if ($userRow['hash_algorithm'] === 'phb' && password_verify($password, $saved)) {
            $this->moveToInteLis($userRow, $password, $saved, $configResult);
            return null;
        }
        if (
            $userRow['hash_algorithm'] === 'sha1'
            && hash_equals($saved, sha1($password . $configResult['password']['salt']))
        ) {
            $saved = $newHash();
            $this->update(['hash_algorithm' => 'phb', 'server_password' => $saved], $user);
            $this->moveToInteLis($userRow, $password, $saved, $configResult);
            return null;
        }
        return $wrong;
    }

    /**
     * Moves a user to the InteLIS password when the right Recency password is also
     * right in InteLIS. The sign-in goes on whatever InteLIS answers.
     *
     * InteLIS counts each wrong password and then locks the user. So it is asked
     * once for each login ID and saved password, not at every sign-in.
     */
    private function moveToInteLis($userRow, string $password, string $saved, array $configResult): void
    {
        $asked = hash('sha256', $userRow['email'] . "\n" . $saved);
        if (
            !InteLisLogin::isSetUp($configResult['vlsm'] ?? [])
            || $userRow['status'] !== 'active'
            || in_array($userRow['intelis_asked'], [$asked, self::NEVER_ASK], true)
        ) {
            return;
        }
        // Admins stay on Recency, so somebody can sign in when InteLIS is down
        $sql = new Sql($this->adapter);
        $role = $sql->prepareStatementForSqlObject(
            $sql->select('roles')->columns(['role_code'])->where(['role_id' => $userRow['role_id']])
        )->execute()->current();
        if (!$role || $role['role_code'] === 'admin') {
            return;
        }

        // Take the question first, so two sign-ins at the same moment ask only once.
        // Each step works only if nobody changed the user in the meantime.
        $unchanged = [
            'user_id' => $userRow['user_id'],
            'email' => $userRow['email'],
            'role_id' => $userRow['role_id'],
            'status' => 'active',
            'server_password' => $saved,
            'password_source' => 'recency',
        ];
        if ($this->update(['intelis_asked' => $asked], $unchanged + ['intelis_asked' => $userRow['intelis_asked']]) === 0) {
            return;
        }

        $inteLis = $this->inteLis ?? new InteLisLogin($configResult['vlsm']);
        $data = match ($inteLis->check(trim($userRow['email']), $password)) {
            InteLisLogin::VERIFIED => [
                'password_source' => 'intelis',
                'intelis_password' => (new CommonService())->passwordHash($password),
                'intelis_verified_at' => date('Y-m-d H:i:s'),
            ],
            InteLisLogin::WRONG, InteLisLogin::RESET => null,
            // No answer about the password: ask again at the next sign-in
            default => ['intelis_asked' => $userRow['intelis_asked']],
        };
        if ($data !== null) {
            $this->update($data, $unchanged + ['intelis_asked' => $asked]);
        }
    }

    /** Signs in the user that InteLIS named. InteLIS checked the password. */
    public function signInFromInteLis(?string $loginId, array $configResult): string
    {
        $alertContainer = new Container('alert');
        $params = ['userName' => (string) $loginId];
        $sql = new Sql($this->adapter);
        $users = $loginId === null ? [] : iterator_to_array($sql->prepareStatementForSqlObject(
            $sql->select()->from(['u' => 'users'])
                ->join(['r' => 'roles'], 'u.role_id = r.role_id', ['role_code'])
                ->where(['u.email' => $loginId, 'u.web_access' => 'yes'])
        )->execute());
        // The database takes é and e for the same letter. InteLIS can have a user for each.
        $sameLogin = static fn ($user): bool => mb_strtolower(trim((string) $user['email'])) === mb_strtolower((string) $loginId);
        // Two users with one login ID cannot say who this is
        $userRow = count($users) === 1 && $sameLogin($users[0]) ? new \ArrayObject($users[0], \ArrayObject::ARRAY_AS_PROPS) : null;

        $error = match (true) {
            $loginId === null => 'The sign-in from InteLIS did not work. Open Recency from InteLIS again, or sign in here.',
            $userRow === null => 'Your InteLIS login has no Recency account. Contact the administrator.',
            $userRow->status !== 'active' => 'Your Recency account is inactive. Contact the administrator.',
            // InteLIS decides only for a user whose password is checked there. The same
            // login ID alone does not prove that both accounts belong to one person.
            $userRow->password_source !== 'intelis' => 'Sign in here with your Recency password.',
            default => null,
        };
        // Signing out of Recency then signs out of InteLIS too. Otherwise the next person at
        // this computer could open Recency from InteLIS as this user.
        $crossLogin = new Container('crossLogin');
        $crossLogin->logged = $error === null;
        if ($error !== null) {
            (new UserLoginHistoryTable($this->adapter))->addUserLoginHistory($params, 'failed');
            $alertContainer->alertMsg = $error;
            $alertContainer->alertType = 'err';
            return 'login';
        }
        return $this->startSession($userRow, $params, $configResult);
    }

    /** Starts the session of a user who proved who they are. Returns the route of the first page. */
    private function startSession($userRow, $params, $configResult): string
    {
        $alertContainer = new Container('alert');
        $logincontainer = new Container('credo');
        $common = new CommonService();
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $globalDb = new GlobalConfigTable($this->adapter);
        $userFacilityMapDb = new UserFacilityMapTable($this->adapter);
        $userLoginHistoryDb = new UserLoginHistoryTable($this->adapter);

        if ($userRow->status == 'inactive') {
            $adminEmail = $globalDb->getGlobalValue('admin_email');
            $adminPhone = $globalDb->getGlobalValue('admin_phone');
            //User log details
            $userLoginHistoryDb->addUserLoginHistory($params, 'locked');
            $alertContainer->alertMsg = 'Your account is inactive. Contact the administrator (' . $adminEmail . ' or ' . $adminPhone . ').';
            $alertContainer->alertType = 'err';
            return 'login';
        }
        $ufmResult = $userFacilityMapDb->select(array('user_id' => $userRow->user_id))->toArray();
        $ufmdata = array();
        foreach ($ufmResult as $val) {
            $ufmdata[] = $val['facility_id'];
        }
        // A session ID known before the sign-in must not work after it
        $logincontainer->getManager()->regenerateId(true);
        // The lists that the last user of this browser can export
        $logincontainer->getManager()->getStorage()->clear('query');
        $logincontainer->getManager()->getStorage()->clear('inteLisLink');
        $logincontainer->userId = $userRow->user_id;
        $logincontainer->roleId = $userRow->role_id;
        $logincontainer->roleCode = $userRow->role_code;
        $logincontainer->userName = ucwords($userRow->user_name);
        $logincontainer->userEmail = ucwords($userRow->email);
        $logincontainer->facilityMap = $ufmdata === [] ? null : implode(',', $ufmdata);

        $logincontainer->crossLoginPass = null;
        if (isset($params['loginPassword']) && !empty($configResult['vlsm']['crosslogin']) && $configResult['vlsm']['crosslogin'] === true) {
            $logincontainer->crossLoginPass = $common->encrypt($params['loginPassword'], base64_decode($configResult['vlsm']['crosslogin-salt']));
        }

        if (trim($userRow->role_code) != "remote_order_user") {
            $nonRemoteUserQuery = $sql->select()->from(array('r' => 'recency'))
                ->columns(array('count' => new Expression('COUNT(*)')))
                ->where('(term_outcome = "" OR term_outcome IS NULL)');

            $nonRemoteUserQuery->where(FacilityLimit::of('r.facility_id'));
            $alertNonRemoteUserQueryStr = $sql->buildSqlString($nonRemoteUserQuery);

            $alertNonRemoteUserQueryResult = $dbAdapter->query($alertNonRemoteUserQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
            if (isset($alertNonRemoteUserQueryResult['count']) && $alertNonRemoteUserQueryResult['count'] > 0) {
                //$logincontainer->nonRemoteUserMsg = 'There are ' . $alertNonRemoteUserQueryResult['count'] . ' pending Recency Assay Tests ';
            } else {
                $logincontainer->nonRemoteUserMsg = '';
            }
        }
        // VL Pending result alert
        $alertQuery = $sql->select()->from(array('r' => 'recency'))->columns(array('count' => new Expression('COUNT(*)')))
            ->join(array('ufm' => 'user_facility_map'), 'r.facility_id=ufm.facility_id', array())
            ->join(array('u' => 'users'), 'ufm.user_id=u.user_id', array())
            ->where(array('term_outcome' => 'Assay Recent', 'vl_result IS NULL', 'u.user_id' => $logincontainer->userId));
        $alertQueryStr = $sql->buildSqlString($alertQuery);
        $alertResult = $dbAdapter->query($alertQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
        if (isset($alertResult['count']) && $alertResult['count'] > 0) {
            $alertContainer->alertMsg = 'There are ' . $alertResult['count'] . ' recent results without a viral load result.';
            $alertContainer->alertType = 'info';
        }
        //User log details
        $userLoginHistoryDb->addUserLoginHistory($params, 'successful');
        if ($userRow->role_code == 'VLTS') {
            return 'vl-data';
        } elseif ($userRow->role_code != 'admin') {
            return 'recency';
        } elseif ($userRow->role_code == 'manager') {
            return 'recency';
        } else {
            return 'recency';
        }
    }

    public function loginProcessDetails($params, $configResult)
    {
        $alertContainer = new Container('alert');
        $logincontainer = new Container('credo');
        $captchaSession = new Container('captcha');
        $crossLoginSession = new Container('crossLogin');
        $crossLoginSession->logged = false;

        $userLoginHistoryDb = new UserLoginHistoryTable($this->adapter);

        // A solved captcha covers one sign-in attempt. It used to stay solved for
        // the whole session, so one solved image allowed unlimited password guesses.
        // A cross-login skips the captcha: its token needs the crosslogin-salt key.
        $captchaSolved = ($captchaSession->status ?? '') === 'success';
        unset($captchaSession->status);
        $isCrossLogin = !empty($params['u']) && !empty($params['t']) && !empty($configResult['vlsm']['crosslogin']);
        if (!$captchaSolved && !$isCrossLogin) {
            //User log details
            $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
            $alertContainer->alertMsg = 'The text does not match the image. Try again.';
            $alertContainer->alertType = 'err';
            return 'login';
        }
        /* Cross login credential check */
        if ((isset($params['u']) && $params['u'] != "") && (isset($params['t']) && $params['t'] != "") && $configResult['vlsm']['crosslogin']) {
            $params['userName'] = base64_decode($params['u']);
            try {
                $decryptedPassword = CommonService::decrypt($params['t'], base64_decode($configResult['vlsm']['crosslogin-salt']));
            } catch (\Throwable) {
                // Not made with the shared key, or altered on the way
                $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
                $alertContainer->alertMsg = 'The email address or password is incorrect.';
                $alertContainer->alertType = 'err';
                return 'login';
            }
            $params['loginPassword'] = $decryptedPassword;
        } elseif (!$configResult['vlsm']['crosslogin'] && !isset($params['userName']) && trim($params['userName']) == "") {
            //User log details
            $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
            $alertContainer->alertMsg = 'Sign-in through InteLIS is not set up. Sign in here with your email address.';
            $alertContainer->alertType = 'err';
            return 'login';
        }

        if (isset($params['userName']) && trim($params['userName']) != "" && trim($params['loginPassword']) != "") {
            $dbAdapter = $this->adapter;
            $sql = new Sql($dbAdapter);

            /* Hash alg */
            $sQuery = $sql->select()->from(array('u' => 'users'))
                ->join(array('r' => 'roles'), 'u.role_id = r.role_id', array('role_code'))
                ->where(array('u.email' => $params['userName'], 'u.web_access' => 'yes'));
            $sQueryStr = $sql->buildSqlString($sQuery);
            $userRow = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
            // Every sign-in checks the password, cross-login included. The token
            // authenticates the password only, not the email in u, so a cross-login
            // must never be trusted on its own: a valid token with another user's
            // email would sign in as that user.
            $error = $this->passwordError($userRow, $params['userName'], $params['loginPassword'], $configResult);
            if ($error !== null) {
                $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
                $alertContainer->alertMsg = $error;
                $alertContainer->alertType = 'err';
                return 'login';
            }

            if ($userRow) {
                return $this->startSession($userRow, $params, $configResult);
            } else {
                //User log details
                $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
                $alertContainer->alertMsg = 'The email address or password is incorrect.';
                $alertContainer->alertType = 'err';
                return 'login';
            }
        } else {
            //User log details
            $userLoginHistoryDb->addUserLoginHistory($params, 'failed');
            $alertContainer->alertMsg = 'The email address or password is incorrect.';
            $alertContainer->alertType = 'err';
            return 'login';
        }
    }

    public function fetchUserDetails($parameters, $acl)
    {

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
        * you want to insert a non-database field (for example a counter or static image)
        */
        $sessionLogin = new Container('credo');
        $aColumns = array('u.user_name', 'r.role_name', 'u.email', 'u.server_password', 'u.alt_email', 'u.mobile', 'u.alt_mobile', 'u.job_responsibility', 'u.comments', 'u.status');
        $orderColumns = array('u.user_name', 'r.role_name', 'u.email', 'u.server_password', 'u.alt_email', 'u.mobile', 'u.alt_mobile', 'u.job_responsibility', 'u.comments', 'u.status');

        /* Paging */
        $sLimit = "";
        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $sOffset = $parameters['iDisplayStart'];
            $sLimit = $parameters['iDisplayLength'];
        }

        /* Ordering */
        $sOrder = "";
        if (isset($parameters['iSortCol_0'])) {
            for ($i = 0; $i < (int) $parameters['iSortingCols']; $i++) {
                if ($parameters['bSortable_' . (int) $parameters['iSortCol_' . $i]] == "true") {
                    $sOrder .= $aColumns[(int) $parameters['iSortCol_' . $i]] . " " . ($parameters['sSortDir_' . $i]) . ",";
                }
            }
            $sOrder = substr_replace($sOrder, "", -1);
        }

        /*
        * Filtering
        * NOTE this does not match the built-in DataTables filtering which does it
        * word by word on any field. It's possible to do here, but concerned about efficiency
        * on very large tables, and MySQL's regex functionality is very limited
        */

        $sWhere = "";
        if (isset($parameters['sSearch']) && $parameters['sSearch'] != "") {
            $searchArray = explode(" ", $parameters['sSearch']);
            $sWhereSub = "";
            foreach ($searchArray as $search) {
                if ($sWhereSub == "") {
                    $sWhereSub .= "(";
                } else {
                    $sWhereSub .= " AND (";
                }
                $colSize = count($aColumns);

                for ($i = 0; $i < $colSize; $i++) {
                    if ($i < $colSize - 1) {
                        $sWhereSub .= $aColumns[$i] . " LIKE '%" . ($search) . "%' OR ";
                    } else {
                        $sWhereSub .= $aColumns[$i] . " LIKE '%" . ($search) . "%' ";
                    }
                }
                $sWhereSub .= ")";
            }
            $sWhere .= $sWhereSub;
        }
        /* Individual column filtering */
        $counter = count($aColumns);

        /* Individual column filtering */
        for ($i = 0; $i < $counter; $i++) {
            if (isset($parameters['bSearchable_' . $i]) && $parameters['bSearchable_' . $i] == "true" && $parameters['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere .= $aColumns[$i] . " LIKE '%" . ($parameters['sSearch_' . $i]) . "%' ";
                } else {
                    $sWhere .= " AND " . $aColumns[$i] . " LIKE '%" . ($parameters['sSearch_' . $i]) . "%' ";
                }
            }
        }

        /*
          * SQL queries
          * Get data to display
          */
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $roleId = $sessionLogin->roleId;

        $sQuery = $sql->select()->from(array('u' => 'users'))
            ->join(array('r' => 'roles'), 'u.role_id = r.role_id', array('role_name'));

        if (!empty($sWhere)) {
            $sQuery->where($sWhere);
        }

        if (!empty($sOrder)) {
            $sQuery->order($sOrder);
        }

        if (isset($sLimit) && isset($sOffset)) {
            $sQuery->limit($sLimit);
            $sQuery->offset($sOffset);
        }

        $sQueryStr = $sql->buildSqlString($sQuery); // Get the string of the Sql, instead of the Select-instance
        //   echo $sQueryStr;die;
        $rResult = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE);

        /* Data set length after filtering */
        $sQuery->reset('limit');
        $sQuery->reset('offset');
        $tQueryStr = $sql->buildSqlString($sQuery); // Get the string of the Sql, instead of the Select-instance
        $tResult = $dbAdapter->query($tQueryStr, $dbAdapter::QUERY_MODE_EXECUTE);
        $iFilteredTotal = count($tResult);
        $output = array(
            "sEcho" => (int) $parameters['sEcho'],
            "iTotalRecords" => count($tResult),
            "iTotalDisplayRecords" => $iFilteredTotal,
            "aaData" => array()
        );

        $roleCode = $sessionLogin->roleCode;
        $update = (bool) $acl->isAllowed($roleCode, 'Application\Controller\UserController', 'edit');

        foreach ($rResult as $aRow) {
            $aRow = ListRequest::escape($aRow);

            $row = array();
            $row[] = ucwords($aRow['user_name']);
            $row[] = ucwords($aRow['role_name']);
            $row[] = $aRow['email'];
            $row[] = $aRow['mobile'];
            $row[] = $aRow['job_responsibility'];
            $row[] = ucwords($aRow['status']);
            if ($update) {
                $row[] = '<a href="/user/edit/' . base64_encode($aRow['user_id']) . '" class="btn btn-default" style="margin-right: 2px;" title="Edit"><i class="far fa-edit"></i>Edit</a>';
            }
            $output['aaData'][] = $row;
        }

        return $output;
    }

    public function fetchAllUserDetails()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery =  $sql->select()->from('users')
            ->where(array('status' => 'active'));
        $sQueryStr = $sql->buildSqlString($sQuery);
        return $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }

    public function addUserDetails($params)
    {
        $common = new CommonService();
        $mapDb = new UserFacilityMapTable($this->adapter);
        if (isset($params['userName']) && trim($params['userName']) != "") {
            $password = $common->passwordHash($params['servPass']);
            $data = array(
                'user_name' => $params['userName'],
                'role_id' => base64_decode($params['roleName']),
                'email' => $params['email'],
                'server_password' => $password,
                'alt_email' => $params['altEmail'],
                'mobile' => $params['mobile'],
                'alt_mobile' => $params['altMobile'],
                'job_responsibility' => $params['JobResponse'],
                'comments' => $params['comments'],
                'status' => $params['userStatus'],
                'web_access' => $params['webAccess'],
                'hash_algorithm' => 'phb',
                'qc_sync_in_days' => $params['noOfDays']
            );
            $this->insert($data);
            $lastInsertedId = $this->lastInsertValue;
            if ($lastInsertedId > 0 && $params['selectedMapFacility'] != '') {
                $mapArray = explode(",", $params['selectedMapFacility']);
                foreach ($mapArray as $facilityId) {
                    $mapData = array(
                        'user_id' => $lastInsertedId,
                        'facility_id' => base64_decode($facilityId)
                    );
                    $mapDb->insert($mapData);
                }
            }
        }
        return $lastInsertedId;
    }

    public function fetchUserDetailsById($userId)
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('users')
            ->where(array('user_id' => $userId));
        $sQueryStr = $sql->buildSqlString($sQuery); // Get the string of the Sql, instead of the Select-instance
        $rResult = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
        //facility map
        $umQuery = $sql->select()->from(array('um' => 'user_facility_map'))
            ->join(array('f' => 'facilities'), 'f.facility_id=um.facility_id', array('facility_name', 'facility_type_id'))
            ->where(array('um.user_id' => $userId));
        $umQueryStr = $sql->buildSqlString($umQuery);
        $rResult['facilityMap'] = $dbAdapter->query($umQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        return $rResult;
    }

    /** The columns for a new password. None when the form has no password or InteLIS keeps it. */
    private function newPassword($params, string $source): array
    {
        if (($params['servPass'] ?? '') === '' || $source === 'intelis') {
            return [];
        }
        return [
            'server_password' => (new CommonService())->passwordHash($params['servPass']),
            'hash_algorithm' => 'phb'
        ];
    }

    public function updateUserDetails($params, $configResult)
    {
        $common = new CommonService();
        $mapDb = new UserFacilityMapTable($this->adapter);

        if (isset($params['userId']) && trim($params['userId']) != "") {
            $data = array(
                'user_name' => $params['userName'],
                'role_id' => base64_decode($params['roleName']),
                'email' => $params['email'],
                'alt_email' => $params['altEmail'],
                'mobile' => $params['mobile'],
                'alt_mobile' => $params['altMobile'],
                'job_responsibility' => $params['JobResponse'],
                'comments' => $params['comments'],
                'status' => $params['userStatus'],
                'web_access' => $params['webAccess'],
                'qc_sync_in_days' => $params['noOfDays']

            );
            $before = $this->select(['user_id' => base64_decode($params['userId'])])->current();
            $data['password_source'] = in_array($params['passwordSource'] ?? '', ['recency', 'intelis'], true)
                ? $params['passwordSource']
                : $before['password_source'];
            if ($data['password_source'] !== $before['password_source']) {
                $problem = null;
                if ($data['password_source'] === 'intelis' && !InteLisLogin::isSetUp($configResult['vlsm'] ?? [])) {
                    $problem = 'The user is not changed. Sign-in through InteLIS is not set up on this server.';
                } elseif ($data['password_source'] === 'recency' && empty(trim($params['servPass'] ?? ''))) {
                    // The old Recency password can be years old
                    $problem = 'The user is not changed. Enter a new password to change the user back to Recency.';
                }
                if ($problem !== null) {
                    $alert = new Container('alert');
                    $alert->alertMsg = $problem;
                    $alert->alertType = 'err';
                    return 0;
                }
            }
            // The offline password belongs to one InteLIS login
            if ($data['email'] !== $before['email'] || $data['password_source'] !== $before['password_source']) {
                $data += self::NO_OFFLINE_PASSWORD;
            }
            if ($data['password_source'] !== $before['password_source']) {
                $data['intelis_asked'] = $data['password_source'] === 'recency' ? self::NEVER_ASK : null;
            }
            $newPassword = $this->newPassword($params, $data['password_source']);
            $this->update($data + $newPassword, array('user_id' => base64_decode($params['userId'])));
            $lastInsertedId = base64_decode($params['userId']);
            if ($newPassword !== []) {
                (new SignInLimit($this->adapter, $data['email']))->clear();
            }

            $mapDb->delete("user_id=" . $lastInsertedId);
            if ($params['selectedMapFacility'] != '') {
                $mapArray = explode(",", $params['selectedMapFacility']);
                foreach ($mapArray as $facilityId) {
                    $mapData = array(
                        'user_id' => $lastInsertedId,
                        'facility_id' => base64_decode($facilityId)
                    );
                    $mapDb->insert($mapData);
                }
            }
        }
        return $lastInsertedId;
    }

    //login by api
    public function userLoginApi($params, $configResult)
    {
        if (isset($params['email']) && !empty($params['email']) && isset($params['password']) && !empty($params['password'])) {
            $common = new CommonService();
            $dbAdapter = $this->adapter;
            $sql = new Sql($dbAdapter);
            $globalDb = new GlobalConfigTable($this->adapter);
            /* Hash alg */
            $sQuery = $sql->select()->from(array('u' => 'users'))->where(array('email' => $params['email']));
            $sQueryStr = $sql->buildSqlString($sQuery);
            $userRow = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
            $error = $this->passwordError($userRow, $params['email'], $params['password'], $configResult);
            if ($error !== null) {
                return ['status' => 'fail', 'message' => $error];
            }

            if (isset($userRow['user_id']) && $userRow['user_id'] != '' && $userRow['status'] == 'active') {
                $auth = $common->generateRandomString(16);
                $secretKey = $userRow->secret_key != '' ? $userRow->secret_key : $common->generateRandomString(32);
                // \Zend\Debug\Debug::dump($rResult['user_id']);die;
                $id = $this->update(array('auth_token' => $auth, 'secret_key' => $secretKey), array('user_id' => $userRow['user_id']));
                if ($id > 0) {
                    $response['status'] = 'success';
                    $response["userDetails"] = array(
                        'userId' => $userRow->user_id,
                        'userName' => $userRow->user_name,
                        'userEmailAddress' => $userRow->email,
                        'noOfDays' => $userRow->qc_sync_in_days,
                        'authToken' => $auth,
                        'secretKey' => $secretKey
                    );
                    $response["message"] = "Logged in successfully";
                } else {
                    $response["status"] = "fail";
                    $response["message"] = "Please try again!";
                }
            } elseif ($userRow['status'] == 'inactive') {
                $adminEmail = $globalDb->getGlobalValue('admin_email');
                $adminPhone = $globalDb->getGlobalValue('admin_phone');
                $response['message'] = 'Your account is inactive. Contact the administrator (' . $adminEmail . ' or ' . $adminPhone . ').';
                $response['status'] = 'fail';
            } else {
                $response["status"] = "fail";
                $response["message"] = "Please check your login credentials!";
            }
        } else {
            $response["status"] = "fail";
            $response["message"] = "Please check your login credentials!";
        }
        return $response;
    }
    public function updateProfile($params, $configResult)
    {

        $common = new CommonService();
        if (isset($params['userId']) && trim($params['userId']) != "") {
            $data = array(
                'user_name' => $params['userName'],
                'alt_email' => $params['altEmail'],
                'mobile' => $params['mobile'],
                'alt_mobile' => $params['altMobile'],
                'job_responsibility' => $params['JobResponse'],
                'comments' => $params['comments'],
            );
            $user = $this->select(['user_id' => base64_decode($params['userId'])])->current();
            $data += $this->newPassword($params, $user['password_source']);
            $updateResult = $this->update($data, array('user_id' => base64_decode($params['userId'])));
        }
        return $updateResult;
    }

    public function updatePasswordFromVLSMAPI($params, $configResult)
    {
        $upId = 0;
        $response = array();
        $common = new CommonService();
        // Anyone can reach this endpoint without signing in. The token alone
        // does not prove the caller is InteLIS: every InteLIS user sees their
        // own token in the cross-login link, and could post it with another
        // user's login id. So only the InteLIS server's addresses are accepted.
        $callerIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $allowedIps = (array) ($configResult['vlsm']['password-sync-ips'] ?? []);
        if (
            empty($configResult['vlsm']['crosslogin']) ||
            $callerIp === '' ||
            !in_array($callerIp, $allowedIps, true)
        ) {
            // The caller's own address, so an admin can add the InteLIS server
            return array('status' => 'fail', 'message' => 'Password sync is not allowed from ' . $callerIp);
        }
        $loginId = is_string($params['u'] ?? null) ? trim($params['u']) : '';
        $token = is_string($params['t'] ?? null) ? $params['t'] : '';
        // Only a token encrypted with the shared cross-login salt may change a password
        try {
            $decryptedPassword = ($loginId !== '' && $token !== '')
                ? (string) $common->decrypt($token, base64_decode($configResult['vlsm']['crosslogin-salt']))
                : '';
        } catch (\Throwable $e) {
            $decryptedPassword = '';
        }
        $check = $decryptedPassword !== '' ? $this->select(array('email' => $loginId))->current() : null;
        if ($check) {
            $passwordHash = $common->passwordHash($decryptedPassword);
            $data = array(
                'hash_algorithm' => 'phb',
                'server_password' => $passwordHash
            );
            $upId = $this->update($data, array('user_id' => $check['user_id']));
            if ($upId > 0) {
                $response['status'] = "success";
                $response['message'] = "Profile updated successfully!";
            } else {
                $response['status'] = "fail";
                $response['message'] = "Profile not updated!";
            }
        } else {
            $response['status'] = "fail";
            $response['message'] = "Profile not updated!";
        }
        return $response;
    }

}

<?php

namespace Application\Model;

use Application\Service\ListRequest;
use Application\Service\LogoImage;
use Application\Service\SaveProblem;
use Laminas\Config\Reader\Ini;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Expression;
use Laminas\Session\Container;
use Laminas\Db\Adapter\Adapter;
use Laminas\Config\Writer\PhpArray;
use Application\Service\CommonService;
use Laminas\Db\TableGateway\AbstractTableGateway;

class GlobalConfigTable extends AbstractTableGateway
{

    /** Old mail settings. Nothing reads them: the app sends email with the settings in config/autoload. */
    public const UNUSED = ['email_password', 'mail_host', 'mail_port', 'mail_ssl', 'mail_auth'];

    /** The updates write the versions. The logo has its own upload. */
    public const NOT_TYPED = ['db_version', 'app_version', 'logo_image'];

    protected $table = 'global_config';
    protected $adapter;

    public function __construct(Adapter $adapter)
    {
        $this->adapter = $adapter;
    }

    public function fetchGlobalConfigDetails($parameters)
    {
        /* Array of database columns which should be read and sent back to DataTables. Use a space where
        * you want to insert a non-database field (for example a counter or static image)
        */
        $sessionLogin = new Container('credo');
        $role = $sessionLogin->roleId;
        $roleCode = $sessionLogin->roleCode;
        $common = new CommonService();
        $aColumns = array('display_name', 'global_value');
        $orderColumns = array('display_name', 'global_value');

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

        $sQuery = $sql->select()->from('global_config');
        $sQuery->where->notIn('global_name', self::UNUSED);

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

        $role = $sessionLogin->roleCode;
        $update = true;
        foreach ($rResult as $aRow) {
            $aRow = ListRequest::escape($aRow);
            $row = array();
            $row[] = ($aRow['display_name']);
            if ($aRow['global_name'] == 'logo_image') {
                $row[] = '<img src="/uploads/logo_image/' . $aRow['global_value'] . '" style="width:100px;height:100px;"/><br>';
            }
            $row[] = ($aRow['global_value']);

            $output['aaData'][] = $row;
        }
        return $output;
    }

    public function fetchGlobalConfigAllDetails()
    {
        return $this->select()->toArray();
    }

    public function fetchGlobalConfig()
    {
        $res =  $this->select()->toArray();
        $response = array();
        foreach ($res as $row) {
            $response[$row['global_name']] = $row['global_value'];
        }

        return $response;
    }

    public function updateGlobalConfigDetails($params)
    {
        $result = 1;
        // The database finds HEADER and header alike, so compare with the exact names
        $typed = array_diff(array_column($this->select()->toArray(), 'global_name'), self::UNUSED, self::NOT_TYPED);
        foreach ($params as $fieldName => $fieldValue) {
            if (!in_array($fieldName, $typed, true)) {
                continue;
            }
            $this->update(array('global_value' => $fieldValue), array('global_name' => $fieldName));
        }

        $selectedDataIndex = explode(",", $params['selectedRecencyDataAttr']);
        sort($selectedDataIndex);
        $decodeAllFields  = json_decode($params['allFields']);
        foreach ($selectedDataIndex as $index) {
            $selectedValue[] = $decodeAllFields[$index];
        }
        $MantatoryUpdateResult = $this->update(array('global_value' => implode(",", $selectedValue)), array('global_name' => 'mandatory_fields'));

        $selectedDataIndex2 = explode(",", $params['selectedRecencyDataAttr2']);
        sort($selectedDataIndex2);
        $decodeAllFields2  = json_decode($params['allFields2']);
        foreach ($selectedDataIndex2 as $index) {
            $selectedValue2[] = $decodeAllFields2[$index];
        }
        $MantatoryUpdateResult2 = $this->update(array('global_value' => implode(",", $selectedValue2)), array('global_name' => 'display_fields'));

        // Last, because a rollback cannot bring back a deleted file
        $oldLogo = $this->getGlobalValue('logo_image');
        $uploaded = $_FILES['logo_image'] ?? [];
        if (($uploaded['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $newLogo = LogoImage::save($uploaded, LogoImage::folder());
            if ($newLogo === null) {
                SaveProblem::show('The logo was not saved. Choose a PNG, JPEG or GIF image with at most 3000 x 3000 pixels. The other changes are saved.');
            } else {
                $this->update(['global_value' => $newLogo], ['global_name' => 'logo_image']);
                LogoImage::delete($oldLogo, LogoImage::folder());
            }
        } elseif (!empty($params['removeLogoImage'])) {
            $this->update(['global_value' => ''], ['global_name' => 'logo_image']);
            LogoImage::delete($oldLogo, LogoImage::folder());
        }

        if ($MantatoryUpdateResult > 0 || $MantatoryUpdateResult2 > 0) {
            $result = 1;
        }
        return $result;
    }

    public function getGlobalValue($globalName)
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('global_config')->where(array('global_name' => $globalName));
        $sQueryStr = $sql->buildSqlString($sQuery);
        $configValues = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        return $configValues[0]['global_value'];
    }

    public function fetchAllGlobalConfigDataForMenu()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery =  $sql->select()->from('global_config');
        $sQueryStr = $sql->buildSqlString($sQuery);
        return $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }
}

<?php

namespace Application\Service;

use Laminas\Mvc\Controller\AbstractController;
use Laminas\Permissions\Acl\Acl;

/**
 * Says whether a role may call an action. The Roles page lists pages only, so an
 * action that a page calls in the background follows the pages that use it.
 * An action found in neither place is refused.
 */
final class PageAccess
{
    /** Lookups that most pages share: any signed-in user may call them. */
    private const ANY_USER = [
        'Common/get-province', 'Common/get-district', 'Common/get-city', 'Common/get-facility',
        'Common/get-province-district-id', 'Common/set-session', 'Facilities/get-facility-by-location',
    ];

    /** Action => the pages that call it. One allowed page is enough. */
    private const USED_BY = [
        // The forms that check whether a name already exists
        'Common/index' => [
            'City/add', 'City/edit', 'District/add', 'District/edit', 'Province/add', 'Province/edit', 'Facilities/add', 'Facilities/edit',
            'Roles/add', 'Roles/edit', 'Settings/add', 'Settings/edit', 'Settings/add-sample', 'Settings/edit-sample',
            'User/add', 'User/edit', 'User/edit-profile',
        ],
        'Index/set-sample-first-chart' => ['Index/index'],
        'Manifests/get-samples-by-testing-site' => ['Manifests/add', 'Manifests/edit'],
        'Monitoring/get-api-params' => ['Monitoring/api-history'],
        'Monitoring/update-alert-status' => ['Monitoring/system-alerts'],
        'QualityCheck/get-district-wise-quality-check-invalid' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-kit-lot-number-chart' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-month-wise-quality-control' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-pass-rate-by-facility' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-quality-result-wise-term-outcome-chart' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-sample-lot-chart' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-testing-quality-invalid-chart' => ['Index/quality-control-dashboard'],
        'QualityCheck/get-testing-quality-negative-chart' => ['Index/quality-control-dashboard'],
        'Recency/check-patient-id-validation' => ['Recency/add', 'Recency/edit'],
        'Recency/email-result-samples' => ['Recency/email-result'],
        'Recency/get-district-wise-missing-viralload' => ['Index/index'],
        'Recency/get-final-outcome-chart' => ['Index/index'],
        'Recency/get-kit-lot-info' => ['Recency/add', 'Recency/edit', 'QualityCheck/add', 'QualityCheck/edit'],
        'Recency/get-location-based-facility' => ['Recency/add', 'Recency/edit'],
        'Recency/get-modality-wise-final-outcome-chart' => ['Index/index'],
        'Recency/get-modality-wise-missing-viralload' => ['Index/index'],
        'Recency/get-recency-all-data-count' => ['Index/index'],
        'Recency/get-recency-date-based-test-kit' => ['Recency/add', 'Recency/edit'],
        'Recency/get-recency-lab-activity-chart' => ['Index/index'],
        'Recency/get-recent-infection-by-sex' => ['Index/index'],
        'Recency/map-manage-columns' => ['Recency/index'],
        'Recency/recent-infection-by-age-chart' => ['Index/analysis-dashboard'],
        'Recency/recent-infection-by-district-chart' => ['Index/analysis-dashboard'],
        'Recency/recent-infection-by-gender-chart' => ['Index/analysis-dashboard'],
        'Recency/recent-infection-by-month-sex-chart' => ['Index/analysis-dashboard'],
        'Reports/get-age-wise-infection-report' => ['Reports/age-wise-infection-report'],
        'Reports/get-weekly-report' => ['Reports/weekly-report'],
        'Settings/sample-data-index' => ['Settings/index'],
        'User/user-login-history' => ['User/edit-profile'],
    ];

    public static function isAllowed(Acl $acl, ?string $role, string $controller, string $action): bool
    {
        if ($role === null || !$acl->hasRole($role)) {
            return false;
        }
        // The framework runs one method for edit-profile, editProfile and edit.profile
        $method = substr(AbstractController::getMethodFromAction($action), 0, -strlen('Action'));
        $action = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $method));
        if ($acl->hasResource($controller) && $acl->isAllowed($role, $controller, $action)) {
            return true;
        }
        if (!preg_match('/^Application\\\\Controller\\\\(\w+)Controller$/', $controller, $name)) {
            return false;
        }
        $key = $name[1] . '/' . $action;
        if (in_array($key, self::ANY_USER, true)) {
            return true;
        }
        foreach (self::USED_BY[$key] ?? [] as $page) {
            [$pageController, $pageAction] = explode('/', $page);
            $resource = 'Application\Controller\\' . $pageController . 'Controller';
            if ($acl->hasResource($resource) && $acl->isAllowed($role, $resource, $pageAction)) {
                return true;
            }
        }
        return false;
    }
}

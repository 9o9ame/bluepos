<?php

namespace App\Http\Controllers\Api;

use App\Authz\PermissionService;
use App\Http\Controllers\Controller;
use App\Platform\ServiceIntegrationAccess;
use App\Platform\ServiceIntegrationCatalogue;
use App\Security\TenantEntitlementService;
use App\Tenancy\TenantContext;

final class TenantServiceIntegrationController extends Controller
{
    public function index(ServiceIntegrationAccess $access, TenantContext $context, TenantEntitlementService $entitlements, PermissionService $permissions): array
    {
        $result = [];
        $tenant = $context->tenant();
        foreach (ServiceIntegrationCatalogue::definitions() as $service => $definition) {
            if (! $access->mayUse($service)) {
                continue;
            }
            $limit = 'service_'.$service.'_daily';
            $result[] = [
                'service' => $service,
                'name' => $definition['name'],
                'configured_and_allowed' => $access->available($service),
                'daily_limit' => $service === 'realtime' ? null : $entitlements->limit($tenant, $limit),
                'used_today' => $service === 'realtime' ? null : $entitlements->usage($tenant, $limit),
            ];
        }
        if ($entitlements->hasFeature($tenant, 'attendance_machine') && ($permissions->can('attendance.view') || $permissions->can('attendance.manage'))) {
            $result[] = [
                'service' => 'attendance_machine',
                'name' => 'Attendance Machine',
                'configured_and_allowed' => true,
                'can_manage' => $permissions->can('attendance.manage'),
                'daily_limit' => null,
                'used_today' => null,
            ];
        }

        return ['data' => $result];
    }
}

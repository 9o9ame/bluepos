<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Platform\PlatformServiceIntegration;
use App\Platform\ServiceIntegrationAccess;
use App\Platform\ServiceIntegrationCatalogue;

final class TenantServiceIntegrationController extends Controller
{
    public function index(ServiceIntegrationAccess $access): array
    {
        $rows = PlatformServiceIntegration::query()->select('service', 'enabled', 'verified_at')->get()->keyBy('service');
        $result = [];
        foreach (ServiceIntegrationCatalogue::definitions() as $service => $definition) {
            if (! $access->mayUse($service)) {
                continue;
            }
            $row = $rows->get($service);
            $result[] = ['service' => $service, 'name' => $definition['name'], 'configured_and_allowed' => boolval($row?->enabled && $row?->verified_at)];
        }

        return ['data' => $result];
    }
}

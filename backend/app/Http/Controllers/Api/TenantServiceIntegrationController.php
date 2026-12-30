<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Platform\ServiceIntegrationAccess;
use App\Platform\ServiceIntegrationCatalogue;

final class TenantServiceIntegrationController extends Controller
{
    public function index(ServiceIntegrationAccess $access): array
    {
        $result = [];
        foreach (ServiceIntegrationCatalogue::definitions() as $service => $definition) {
            if (! $access->mayUse($service)) {
                continue;
            }
            $result[] = ['service' => $service, 'name' => $definition['name'], 'configured_and_allowed' => $access->available($service)];
        }

        return ['data' => $result];
    }
}

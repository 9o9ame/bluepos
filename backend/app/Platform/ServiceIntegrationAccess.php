<?php

namespace App\Platform;

use App\Authz\PermissionService;
use App\Exceptions\ApiException;
use App\Models\Platform\PlatformServiceIntegration;
use App\Security\TenantEntitlementService;
use App\Tenancy\TenantContext;

/** The only runtime resolver for tenant service adapters. Never use its return
 * value as an API response or place it in job payloads, logs, or browser state.
 */
final class ServiceIntegrationAccess
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantEntitlementService $entitlements,
        private readonly PermissionService $permissions,
    ) {}

    public function mayUse(string $service): bool
    {
        $definition = ServiceIntegrationCatalogue::definitions()[$service] ?? null;

        return $definition && $this->context->hasTenant()
            && $this->entitlements->hasFeature($this->context->tenant(), $definition['feature'])
            && $this->permissions->can('integrations.'.$service.'.use');
    }

    public function resolve(string $service): PlatformServiceIntegration
    {
        if (! $this->mayUse($service)) {
            throw new ApiException('SERVICE_NOT_ALLOWED', 'This service is not allowed for this user and tenant.', 403);
        }
        $row = PlatformServiceIntegration::query()->where('service', $service)->where('enabled', true)->first();
        if (! $row || ! $row->verified_at || ! ServiceIntegrationCatalogue::verifySupported($service, $row->provider)) {
            throw new ApiException('SERVICE_UNAVAILABLE', 'This service is not enabled and verified.', 503);
        }

        return $row;
    }
}

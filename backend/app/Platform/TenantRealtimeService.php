<?php

namespace App\Platform;

use App\Models\Membership;
use App\Models\Platform\PlatformServiceIntegration;
use App\Models\Tenant;
use App\Security\TenantEntitlementService;

final class TenantRealtimeService
{
    public function __construct(private readonly TenantEntitlementService $entitlements, private readonly PusherPublisher $publisher) {}

    /** Owner security inbox stays usable with API refresh/fallback polling when
     * the optional third-party realtime entitlement is not active.
     */
    public function configuration(Tenant $tenant, Membership $recipient): ?array
    {
        if ((int) $recipient->tenant_id !== (int) $tenant->id || ! $recipient->hasOwnerAuthority($tenant->id)
            || ! $this->entitlements->hasFeature($tenant, 'service_realtime')) {
            return null;
        }
        $row = PlatformServiceIntegration::query()->where('service', 'realtime')->where('provider', 'pusher')->where('enabled', true)->first();

        return $row && $row->verified_at ? $row->credentials : null;
    }

    public function notifyOwner(Membership $owner): void
    {
        $tenant = $owner->tenant()->first();
        if (! $tenant) {
            return;
        }
        $config = $this->configuration($tenant, $owner);
        if (! $config) {
            return;
        }
        $this->publisher->publish($config, $this->channel($tenant, $owner), 'device.access.requested', ['type' => 'device_access_requested']);
    }

    public function channel(Tenant $tenant, Membership $member): string
    {
        return 'private-bluepos.tenant.'.$tenant->ulid.'.member.'.$member->ulid;
    }
}

<?php

namespace App\Http\Controllers\Platform;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Platform\PlatformServiceIntegration;
use App\Models\Tenant;
use App\Platform\PlatformAuditLogger;
use App\Platform\ProviderConnectionProbe;
use App\Security\TenantEntitlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlatformTenantIntegrationController extends Controller
{
    public function show(string $tenantUlid, TenantEntitlementService $entitlements): array
    {
        $tenant = Tenant::query()->where('ulid', $tenantUlid)->firstOrFail();
        $profile = $tenant->integration_profiles['whatsapp'] ?? null;
        $config = PlatformServiceIntegration::query()->where('service', 'whatsapp')->first();

        return [
            'entitled' => $entitlements->hasFeature($tenant, 'service_whatsapp'),
            'globally_enabled' => boolval($config?->enabled && $config?->verified_at),
            'sender_configured' => $profile !== null,
            'phone_number_id' => $profile['phone_number_id'] ?? null,
            'business_account_id' => $profile['business_account_id'] ?? null,
            'verified_at' => $profile['verified_at'] ?? null,
            'verification_current' => boolval($profile && $config && hash_equals($profile['configuration_digest'] ?? '', hash('sha256', $config->getRawOriginal('credentials')))),
        ];
    }

    public function update(Request $request, string $tenantUlid, ProviderConnectionProbe $probe, PlatformAuditLogger $audit, TenantEntitlementService $entitlements): array
    {
        $tenant = Tenant::query()->where('ulid', $tenantUlid)->firstOrFail();
        $data = $request->validate(['phone_number_id' => ['required', 'string', 'regex:/^[0-9]{1,30}$/D'], 'business_account_id' => ['required', 'string', 'regex:/^[0-9]{1,30}$/D']]);
        $config = PlatformServiceIntegration::query()->where('service', 'whatsapp')->where('enabled', true)->first();
        if (! $config || ! $config->verified_at) {
            throw new ApiException('SERVICE_UNAVAILABLE', 'Verify and enable the global WhatsApp configuration first.', 422);
        }
        $digest = hash('sha256', $config->getRawOriginal('credentials'));
        if (! $probe->verifyWhatsAppSender($config->credentials, $data['business_account_id'], $data['phone_number_id'])) {
            throw ValidationException::withMessages(['phone_number_id' => 'Cannot verify that this number belongs to the business account with the configured provider credentials.']);
        }
        DB::transaction(function () use ($tenant, $data, $digest, $audit, $request) {
            $senderHash = hash('sha256', $data['phone_number_id']);
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['bluepos:whatsapp-sender:'.$senderHash]);
            $current = PlatformServiceIntegration::query()->where('service', 'whatsapp')->lockForUpdate()->firstOrFail();
            if (! $current->enabled || ! $current->verified_at || ! hash_equals($digest, hash('sha256', $current->getRawOriginal('credentials')))) {
                throw new ApiException('SERVICE_CONFIGURATION_CHANGED', 'Provider configuration changed. Verify sender again.', 409);
            }
            if (Tenant::query()->where('whatsapp_sender_hash', $senderHash)->whereKeyNot($tenant->id)->exists()) {
                throw ValidationException::withMessages(['phone_number_id' => 'This sender is already assigned to another tenant.']);
            }
            $tenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $profiles = $tenant->integration_profiles ?? [];
            $profiles['whatsapp'] = $data + ['configuration_digest' => $digest, 'verified_at' => now()->toIso8601String()];
            $tenant->integration_profiles = $profiles;
            $tenant->whatsapp_sender_hash = $senderHash;
            $tenant->save();
            $audit->record('PLATFORM_TENANT_SENDER_VERIFIED', ['resource_type' => 'tenant', 'resource_ulid' => $tenant->ulid, 'service' => 'whatsapp'], $request);
        });

        return $this->show($tenantUlid, $entitlements);
    }

    public function clear(Request $request, string $tenantUlid, PlatformAuditLogger $audit, TenantEntitlementService $entitlements): array
    {
        DB::transaction(function () use ($request, $tenantUlid, $audit) {
            $tenant = Tenant::query()->where('ulid', $tenantUlid)->lockForUpdate()->firstOrFail();
            $profiles = $tenant->integration_profiles ?? [];
            unset($profiles['whatsapp']);
            $tenant->integration_profiles = $profiles ?: null;
            $tenant->whatsapp_sender_hash = null;
            $tenant->save();
            $audit->record('PLATFORM_TENANT_SENDER_UNASSIGNED', ['resource_type' => 'tenant', 'resource_ulid' => $tenant->ulid, 'service' => 'whatsapp'], $request);
        });

        return $this->show($tenantUlid, $entitlements);
    }
}

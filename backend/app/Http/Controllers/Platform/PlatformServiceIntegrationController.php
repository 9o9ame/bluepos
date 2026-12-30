<?php

namespace App\Http\Controllers\Platform;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Platform\PlatformServiceIntegration;
use App\Platform\PlatformAuditLogger;
use App\Platform\ServiceIntegrationCatalogue;
use App\Platform\ServiceIntegrationVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlatformServiceIntegrationController extends Controller
{
    public function index(): array
    {
        $rows = PlatformServiceIntegration::query()->get()->keyBy('service');

        return ['data' => collect(ServiceIntegrationCatalogue::definitions())->map(
            fn (array $definition, string $service) => $this->safe($service, $definition, $rows->get($service))
        )->values()->all()];
    }

    public function update(Request $request, string $service, PlatformAuditLogger $audit): array
    {
        $definition = ServiceIntegrationCatalogue::definitions()[$service] ?? null;
        abort_unless($definition, 404);
        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', array_keys($definition['providers']))],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:10000'],
            'enabled' => ['required', 'boolean'],
        ]);
        $provider = $data['provider'];
        $fields = $definition['providers'][$provider]['fields'];
        $incoming = $data['credentials'] ?? [];
        if (array_diff(array_keys($incoming), $fields) !== []) {
            throw ValidationException::withMessages(['credentials' => 'Unsupported credential field.']);
        }

        return DB::transaction(function () use ($service, $definition, $provider, $fields, $incoming, $data, $audit, $request): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['bluepos:platform-service:'.$service]);
            $row = PlatformServiceIntegration::query()->where('service', $service)->lockForUpdate()->first();
            $old = $row && $row->provider === $provider ? $row->credentials : [];
            $credentials = [];
            foreach ($fields as $field) {
                $value = $incoming[$field] ?? null;
                $value = is_string($value) && trim($value) !== '' ? trim($value) : ($old[$field] ?? null);
                if ($value === null || $value === '') {
                    throw ValidationException::withMessages(['credentials.'.$field => 'This field is required.']);
                }
                if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw ValidationException::withMessages(['credentials.'.$field => 'Invalid credential format.']);
                }
                $credentials[$field] = $value;
            }
            if ($provider === 'smtp') {
                if (! filter_var($credentials['from_address'], FILTER_VALIDATE_EMAIL) || ! in_array($credentials['port'], ['465', '587'], true)
                    || ! in_array($credentials['encryption'], ['tls', 'ssl'], true)
                    || ! preg_match('/^[a-zA-Z0-9.-]+$/D', $credentials['host'])) {
                    throw ValidationException::withMessages(['credentials' => 'SMTP requires a hostname, port 465/587, TLS/SSL and valid sender address.']);
                }
            }
            $changed = ! $row || $row->provider !== $provider || $old !== $credentials;
            $verified = $changed ? null : $row?->verified_at;
            if ($data['enabled'] && ! $verified) {
                throw ValidationException::withMessages(['enabled' => 'Save the credentials disabled, then verify the provider before enabling.']);
            }
            $row ??= new PlatformServiceIntegration(['service' => $service]);
            $row->provider = $provider;
            if ($changed) {
                $row->credentials = $credentials;
            }
            $row->verified_at = $verified;
            $row->enabled = $data['enabled'];
            $row->save();
            $audit->record('PLATFORM_SERVICE_CONFIGURED', [
                'resource_type' => 'platform_service_integration', 'resource_ulid' => $row->ulid,
                'service' => $service, 'provider' => $provider, 'enabled' => $row->enabled, 'credentials_rotated' => $changed,
            ], $request);

            return $this->safe($service, $definition, $row);
        });
    }

    public function toggle(Request $request, string $service, PlatformAuditLogger $audit): array
    {
        $definition = ServiceIntegrationCatalogue::definitions()[$service] ?? null;
        abort_unless($definition, 404);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return DB::transaction(function () use ($service, $definition, $data, $audit, $request): array {
            $row = PlatformServiceIntegration::query()->where('service', $service)->lockForUpdate()->firstOrFail();
            if ($data['enabled'] && (! $row->verified_at || ! ServiceIntegrationCatalogue::verifySupported($service, $row->provider))) {
                throw ValidationException::withMessages(['enabled' => 'Verify the provider before enabling.']);
            }
            // Disable works even when the encryption key/configuration is invalid.
            $row->enabled = $data['enabled'];
            $row->save();
            $audit->record('PLATFORM_SERVICE_TOGGLED', [
                'resource_type' => 'platform_service_integration', 'resource_ulid' => $row->ulid,
                'service' => $service, 'enabled' => $row->enabled,
            ], $request);

            return $this->safe($service, $definition, $row);
        });
    }

    public function verify(Request $request, string $service, ServiceIntegrationVerifier $verifier, PlatformAuditLogger $audit): array
    {
        $definition = ServiceIntegrationCatalogue::definitions()[$service] ?? null;
        abort_unless($definition, 404);
        $row = PlatformServiceIntegration::query()->where('service', $service)->firstOrFail();
        if (! ServiceIntegrationCatalogue::verifySupported($service, $row->provider)) {
            throw new ApiException('SERVICE_VERIFICATION_UNAVAILABLE', 'This provider adapter is not ready for connection testing.', 422);
        }
        $ciphertext = $row->getRawOriginal('credentials');
        $provider = $row->provider;
        $ok = $verifier->verify($row);

        return DB::transaction(function () use ($service, $definition, $ciphertext, $provider, $ok, $audit, $request): array {
            $fresh = PlatformServiceIntegration::query()->where('service', $service)->lockForUpdate()->firstOrFail();
            if ($fresh->provider !== $provider || $fresh->getRawOriginal('credentials') !== $ciphertext) {
                throw new ApiException('SERVICE_CONFIGURATION_CHANGED', 'Credentials changed. Test the current configuration again.', 409);
            }
            $fresh->verified_at = $ok ? now() : null;
            if (! $ok) {
                $fresh->enabled = false;
            }
            $fresh->save();
            $audit->record('PLATFORM_SERVICE_VERIFIED', [
                'resource_type' => 'platform_service_integration', 'resource_ulid' => $fresh->ulid, 'service' => $service,
                'provider' => $provider, 'success' => $ok,
            ], $request);

            return $this->safe($service, $definition, $fresh) + ['verification_passed' => $ok];
        });
    }

    private function safe(string $service, array $definition, ?PlatformServiceIntegration $row): array
    {
        return [
            'service' => $service, 'name' => $definition['name'], 'feature' => $definition['feature'],
            'providers' => collect($definition['providers'])->map(fn ($p, $key) => [
                'key' => $key, 'label' => $p['label'],
                'fields' => array_map(fn ($field) => ['key' => $field, 'secret' => ServiceIntegrationCatalogue::secretField($field)], $p['fields']),
                'verification_supported' => ServiceIntegrationCatalogue::verifySupported($service, $key),
            ])->values()->all(),
            'provider' => $row?->provider, 'configured' => $row !== null, 'enabled' => $row?->enabled ?? false,
            'verified_at' => $row?->verified_at?->toIso8601String(), 'updated_at' => $row?->updated_at?->toIso8601String(),
            // All fields, including public account identifiers, are write-only here.
            'configured_fields' => $row ? ($definition['providers'][$row->provider]['fields'] ?? []) : [],
        ];
    }
}

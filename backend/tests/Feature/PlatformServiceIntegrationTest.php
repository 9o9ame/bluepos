<?php

namespace Tests\Feature;

use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformServiceIntegration;
use App\Models\TenantFeatureOverride;
use App\Platform\ServiceIntegrationAccess;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PlatformServiceIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_credentials_are_write_only_encrypted_and_verified_before_enablement(): void
    {
        $this->signInPlatformAdmin('svc-integrations');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/models' => Http::response(['data' => []], 200)]);
        $base = '/api/platform/service-integrations';
        $secret = 'test-only-synthetic-api-key-not-real';
        $payload = ['provider' => 'openai', 'credentials' => ['api_key' => $secret], 'enabled' => false];
        $response = $this->putJson($base.'/ai', $payload)->assertOk()->assertJsonPath('configured', true)->assertJsonPath('enabled', false);
        $this->assertStringNotContainsString($secret, $response->getContent());
        $stored = DB::table('platform_service_integrations')->where('service', 'ai')->value('credentials');
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame($secret, PlatformServiceIntegration::query()->where('service', 'ai')->firstOrFail()->credentials['api_key']);
        $this->assertStringNotContainsString($secret, PlatformServiceIntegration::query()->where('service', 'ai')->firstOrFail()->toJson());
        $this->assertStringNotContainsString($secret, $this->getJson($base)->assertOk()->getContent());
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertUnprocessable();
        $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->assertLessThanOrEqual(5, abs(now()->getTimestamp() - PlatformServiceIntegration::query()->where('service', 'ai')->firstOrFail()->verified_at->getTimestamp()));
        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/models' && $request->hasHeader('Authorization', 'Bearer '.$secret));
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        $this->assertStringNotContainsString($secret, PlatformAuditLog::query()->where('resource_type', 'platform_service_integration')->get()->toJson());
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'rotated-test-key'], 'enabled' => false])
            ->assertOk()->assertJsonPath('verified_at', null)->assertJsonPath('enabled', false);
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertUnprocessable();
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['unknown' => 'not accepted'], 'enabled' => false])->assertUnprocessable();
        $this->putJson($base.'/ai', ['provider' => 'groq', 'credentials' => [], 'enabled' => false])->assertUnprocessable();
    }

    public function test_feature_entitlement_and_user_permission_gate_service_access(): void
    {
        $this->signInPlatformAdmin('svc-entitlement');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/models' => Http::response(['data' => []], 200)]);
        $base = '/api/platform/service-integrations';
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'synthetic-access-key'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertOk();
        $this->postJson('/api/platform/auth/logout')->assertOk();

        $this->signInOwner('service-no-entitlement')->assertOk();
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base)->assertUnauthorized();
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'blocked'], 'enabled' => false])->assertUnauthorized();

        $tenant = app(TenantContext::class)->tenant();
        TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'service_ai', 'enabled' => true, 'reason' => 'Test entitlement']);
        $result = $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.service', 'ai')->assertJsonPath('data.0.configured_and_allowed', true);
        $this->assertStringNotContainsString('synthetic-access-key', $result->getContent());
        $this->assertSame('synthetic-access-key', app(ServiceIntegrationAccess::class)->resolve('ai')->credentials['api_key']);
        $this->restrictCurrentMembershipWithoutPermission('integrations.ai.use');
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('service-other-tenant')->assertOk();
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_provider_probes_are_fixed_and_fail_closed_without_leaking_response_body(): void
    {
        $this->signInPlatformAdmin('svc-provider-probes');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response(['data' => []], 200),
            'https://generativelanguage.googleapis.com/v1beta/models' => Http::sequence()
                ->push(['models' => []], 200)->push(['error' => 'provider-sensitive-test-value'], 401),
        ]);
        $base = '/api/platform/service-integrations';
        $this->putJson($base.'/ai', ['provider' => 'groq', 'credentials' => ['api_key' => 'groq-fixture'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->putJson($base.'/ai', ['provider' => 'gemini', 'credentials' => ['api_key' => 'gemini-fixture'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertOk();
        $failed = $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', false)->assertJsonPath('enabled', false);
        $this->assertStringNotContainsString('provider-sensitive-test-value', $failed->getContent());
        Http::assertSent(fn ($r) => $r->url() === 'https://api.groq.com/openai/v1/models' && $r->hasHeader('Authorization', 'Bearer groq-fixture'));
        Http::assertSent(fn ($r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models' && $r->hasHeader('x-goog-api-key', 'gemini-fixture'));
        $this->putJson($base.'/sms', ['provider' => 'twilio', 'credentials' => ['account_sid' => 'test-account', 'auth_token' => 'test-token', 'from_number' => '+10000000000'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/sms/verify')->assertUnprocessable();
        $this->patchJson($base.'/sms/enabled', ['enabled' => true])->assertUnprocessable();
    }

    public function test_staff_without_manage_permission_cannot_configure_or_test(): void
    {
        $this->signInPlatformUser($this->createPlatformStaff('svc-reader', ['platform.integrations.view']));
        $base = '/api/platform/service-integrations';
        $this->getJson($base)->assertOk();
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'blocked'], 'enabled' => false])->assertForbidden();
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertForbidden();
        $this->postJson($base.'/ai/verify')->assertForbidden();
    }
}

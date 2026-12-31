<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformServiceIntegration;
use App\Models\TenantFeatureOverride;
use App\Models\TenantLimitOverride;
use App\Platform\PusherPublisher;
use App\Platform\ServiceIntegrationAccess;
use App\Platform\SmtpConnectionProbe;
use App\Platform\TenantIntegrationRuntime;
use App\Platform\TenantRealtimeService;
use App\Security\TenantEntitlementService;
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
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.service', 'email');
        $this->getJson($base)->assertUnauthorized();
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'blocked'], 'enabled' => false])->assertUnauthorized();

        $tenant = app(TenantContext::class)->tenant();
        TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'service_ai', 'enabled' => true, 'reason' => 'Test entitlement']);
        $result = $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.service', 'ai')->assertJsonPath('data.0.configured_and_allowed', true);
        $this->assertStringNotContainsString('synthetic-access-key', $result->getContent());
        $this->assertSame('synthetic-access-key', app(ServiceIntegrationAccess::class)->resolve('ai')->credentials['api_key']);
        $this->restrictCurrentMembershipWithoutPermission('integrations.ai.use');
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.service', 'email');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('service-other-tenant')->assertOk();
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.service', 'email');
    }

    public function test_available_services_shows_attendance_setup_only_for_entitled_and_permitted_tenant(): void
    {
        $this->signInOwner('attendance-service-menu')->assertOk();
        $tenant = app(TenantContext::class)->tenant();
        // Historical email opt-out is no longer applied; this does not
        // bypass provider activation or explicit user permission.
        TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'service_email', 'enabled' => false, 'reason' => 'Legacy override']);
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.service', 'email')->assertJsonPath('data.0.configured_and_allowed', false);
        TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'attendance_machine', 'enabled' => true, 'reason' => 'Test attendance']);
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.service', 'attendance_machine')->assertJsonPath('data.1.can_manage', true);
        TenantFeatureOverride::query()->where('tenant_id', $tenant->id)->where('feature_key', 'attendance_machine')->update(['enabled' => false]);
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonCount(1, 'data');
        $this->restrictCurrentMembershipWithoutPermission('integrations.email.use');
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
        $this->putJson($base.'/sms', ['provider' => 'twilio', 'credentials' => ['account_sid' => 'test-account', 'auth_token' => 'test-token', 'from_number' => '+10000000000'], 'enabled' => false])->assertUnprocessable();
    }

    public function test_smtp_twilio_pusher_and_manual_recaptcha_probes(): void
    {
        $this->signInPlatformAdmin('svc-more-providers');
        $this->mock(SmtpConnectionProbe::class, fn ($mock) => $mock->shouldReceive('verify')->once()->withArgs(fn ($config) => $config['host'] === 'smtp.example.test' && $config['password'] === 'smtp-fixture')->andReturn(true));
        $this->assertFalse(SmtpConnectionProbe::publicAddress('127.0.0.1'));
        $this->assertFalse(SmtpConnectionProbe::publicAddress('192.168.1.77'));
        $this->assertFalse(SmtpConnectionProbe::publicAddress('100.64.1.1'));
        $this->assertTrue(SmtpConnectionProbe::publicAddress('8.8.8.8'));
        $sid = 'AC'.str_repeat('a', 32);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/'.$sid.'.json' => Http::response(['sid' => $sid, 'status' => 'active']),
            'https://api-ap2.pusher.com/apps/1234/channels*' => Http::response(['channels' => []]),
            'https://www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true, 'hostname' => 'localhost']),
        ]);
        $base = '/api/platform/service-integrations';
        $configs = [
            'email' => ['provider' => 'smtp', 'credentials' => ['host' => 'smtp.example.test', 'port' => '587', 'encryption' => 'tls', 'username' => 'fixture', 'password' => 'smtp-fixture', 'from_address' => 'sender@example.test', 'from_name' => 'Fixture']],
            'sms' => ['provider' => 'twilio', 'credentials' => ['account_sid' => $sid, 'auth_token' => 'twilio-fixture', 'from_number' => '+15551234567']],
            'realtime' => ['provider' => 'pusher', 'credentials' => ['app_id' => '1234', 'app_key' => 'fixture-key', 'app_secret' => 'fixture-secret', 'cluster' => 'ap2']],
            'captcha' => ['provider' => 'recaptcha', 'credentials' => ['site_key' => 'public-site-key', 'secret_key' => 'captcha-fixture']],
        ];
        foreach ($configs as $service => $config) {
            $this->putJson($base.'/'.$service, $config + ['enabled' => false])->assertOk();
            $this->patchJson($base.'/'.$service.'/enabled', ['enabled' => true])->assertUnprocessable();
            if ($service === 'captcha') {
                $this->getJson($base.'/captcha/challenge')->assertOk()->assertJsonPath('site_key', 'public-site-key');
                $this->postJson($base.'/captcha/verify')->assertUnprocessable();
            }
            $this->postJson($base.'/'.$service.'/verify', $service === 'captcha' ? ['captcha_response' => 'manual-token-fixture'] : [], ['Origin' => 'http://localhost'])->assertOk()->assertJsonPath('verification_passed', true);
            $this->patchJson($base.'/'.$service.'/enabled', ['enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        }
        Http::assertSent(function ($request) {
            if (! str_starts_with($request->url(), 'https://api-ap2.pusher.com/apps/1234/channels')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $signature = $query['auth_signature'];
            unset($query['auth_signature']);
            ksort($query);

            return hash_hmac('sha256', "GET\n/apps/1234/channels\n".http_build_query($query), 'fixture-secret') === $signature;
        });
        Http::assertSent(fn ($request) => $request->url() === 'https://www.google.com/recaptcha/api/siteverify' && $request['response'] === 'manual-token-fixture');
    }

    public function test_whatsapp_sender_is_verified_unique_and_invalidated_on_key_rotation(): void
    {
        $first = $this->provisionOwner('sender-a')->tenant;
        $second = $this->provisionOwner('sender-b')->tenant;
        $this->signInPlatformAdmin('svc-sender');
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/v99.0/111/phone_numbers*' => Http::response(['data' => [['id' => '222'], ['id' => '333']]]), 'https://graph.facebook.com/v99.0/333/messages' => Http::response(['messages' => [['id' => 'fixture-message']]])]);
        $base = '/api/platform/service-integrations';
        $config = ['provider' => 'meta_cloud', 'credentials' => ['access_token' => 'meta-fixture', 'api_version' => 'v99.0', 'phone_number_id' => '222', 'business_account_id' => '111'], 'enabled' => false];
        $this->putJson($base.'/whatsapp', $config)->assertOk();
        $this->postJson($base.'/whatsapp/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->patchJson($base.'/whatsapp/enabled', ['enabled' => true])->assertOk();
        $firstPath = '/api/platform/tenants/'.$first->ulid.'/integrations/whatsapp';
        $secondPath = '/api/platform/tenants/'.$second->ulid.'/integrations/whatsapp';
        $assignment = ['phone_number_id' => '333', 'business_account_id' => '111'];
        $this->putJson($firstPath, $assignment)->assertOk()->assertJsonPath('verification_current', true);
        $this->putJson($secondPath, $assignment)->assertUnprocessable();
        $this->putJson($secondPath, ['phone_number_id' => '444', 'business_account_id' => '111'])->assertUnprocessable();
        $this->assertStringNotContainsString('meta-fixture', $this->getJson($firstPath)->assertOk()->getContent());
        $this->putJson('/api/platform/tenants/'.$first->ulid.'/features/service_whatsapp', ['enabled' => true, 'reason' => 'Fixture access'])->assertOk();
        $this->postJson('/api/platform/auth/logout')->assertOk();
        $this->attachTrustedDevice((int) $first->id);
        $this->postJson('/api/auth/login', ['tenant_code' => $first->code, 'username' => 'owner', 'password' => 'password123'])->assertOk();
        $this->getJson('/api/settings/service-integrations')->assertOk()->assertJsonPath('data.1.service', 'whatsapp')->assertJsonPath('data.1.configured_and_allowed', true);
        $resolved = app(ServiceIntegrationAccess::class)->resolveWhatsapp();
        $this->assertSame('333', $resolved['phone_number_id']);
        $this->assertSame('meta-fixture', $resolved['access_token']);
        app(TenantIntegrationRuntime::class)->whatsappTemplate('+15551234567', 'fixture_template', 'en_US', ['fixture']);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v99.0/333/messages');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInPlatformAdmin('svc-rotate');
        $config['credentials']['access_token'] = 'new-meta-fixture';
        $this->putJson($base.'/whatsapp', $config)->assertOk()->assertJsonPath('enabled', false);
        $this->getJson($firstPath)->assertOk()->assertJsonPath('verification_current', false);
    }

    public function test_database_realtime_private_channel_and_provider_gate(): void
    {
        $tenant = $this->provisionOwner('realtime-db')->tenant;
        $this->signInPlatformAdmin('svc-realtime');
        Http::preventStrayRequests();
        Http::fake(['https://api-ap2.pusher.com/apps/1234/channels*' => Http::response(['channels' => []])]);
        $base = '/api/platform/service-integrations';
        $this->putJson($base.'/realtime', ['provider' => 'pusher', 'credentials' => ['app_id' => '1234', 'app_key' => 'public-fixture', 'app_secret' => 'secret-fixture', 'cluster' => 'ap2'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/realtime/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->patchJson($base.'/realtime/enabled', ['enabled' => true])->assertOk();
        $this->putJson('/api/platform/tenants/'.$tenant->ulid.'/features/service_realtime', ['enabled' => true, 'reason' => 'Fixture access'])->assertOk();
        $this->postJson('/api/platform/auth/logout')->assertOk();
        $this->attachTrustedDevice((int) $tenant->id);
        $this->postJson('/api/auth/login', ['tenant_code' => $tenant->code, 'username' => 'owner', 'password' => 'password123'])->assertOk();
        $owner = app(TenantContext::class)->membership();
        $response = $this->getJson('/api/settings/realtime')->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('key', 'public-fixture');
        $this->assertStringNotContainsString('secret-fixture', $response->getContent());
        $channel = 'private-bluepos.tenant.'.$tenant->ulid.'.member.'.$owner->ulid;
        $this->postJson('/api/settings/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertOk()->assertJsonPath('auth', 'public-fixture:'.hash_hmac('sha256', '123.456:'.$channel, 'secret-fixture'));
        $this->postJson('/api/settings/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel.'-wrong'])->assertForbidden();
        $this->mock(PusherPublisher::class, fn ($mock) => $mock->shouldReceive('publish')->once()->withArgs(fn ($config, $sentChannel, $event, $data) => $config['app_secret'] === 'secret-fixture' && $sentChannel === $channel && $event === 'device.access.requested' && $data === ['type' => 'device_access_requested']));
        app(TenantRealtimeService::class)->notifyOwner($owner);
        PlatformServiceIntegration::query()->where('service', 'realtime')->update(['enabled' => false]);
        $this->getJson('/api/settings/realtime')->assertOk()->assertJsonPath('enabled', false);
        $this->postJson('/api/settings/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden();
    }

    public function test_ai_runtime_respects_configured_model_and_existing_plan_daily_limit(): void
    {
        $tenant = $this->provisionOwner('runtime-budget')->tenant;
        $this->signInPlatformAdmin('svc-runtime');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.com/v1/models' => Http::response(['data' => [['id' => 'fixture-model']]]),
            'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'fixture reply']]]]),
        ]);
        $base = '/api/platform/service-integrations';
        $this->putJson($base.'/ai', ['provider' => 'openai', 'credentials' => ['api_key' => 'ai-runtime-fixture', 'model' => 'fixture-model'], 'enabled' => false])->assertOk();
        $this->postJson($base.'/ai/verify')->assertOk()->assertJsonPath('verification_passed', true);
        $this->patchJson($base.'/ai/enabled', ['enabled' => true])->assertOk();
        $this->putJson('/api/platform/tenants/'.$tenant->ulid.'/features/service_ai', ['enabled' => true, 'reason' => 'Runtime fixture'])->assertOk();
        TenantLimitOverride::query()->create(['tenant_id' => $tenant->id, 'limit_key' => 'service_ai_daily', 'value' => 1, 'reason' => 'Quota fixture']);
        $this->postJson('/api/platform/auth/logout')->assertOk();
        $this->attachTrustedDevice((int) $tenant->id);
        $this->postJson('/api/auth/login', ['tenant_code' => $tenant->code, 'username' => 'owner', 'password' => 'password123'])->assertOk();
        $runtime = app(TenantIntegrationRuntime::class);
        $this->assertSame('fixture reply', $runtime->aiText('Synthetic question'));
        try {
            $runtime->aiText('Must not reach provider');
            $this->fail('Expected quota rejection');
        } catch (ApiException $e) {
            $this->assertSame('SERVICE_LIMIT_REACHED', $e->errorKey);
        }
        $this->assertSame(1, app(TenantEntitlementService::class)->usage($tenant, 'service_ai_daily'));
        Http::assertSentCount(2); // one read-only connection probe and one operation.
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

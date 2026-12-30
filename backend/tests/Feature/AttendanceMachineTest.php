<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\TenantFeatureOverride;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

final class AttendanceMachineTest extends TestCase
{
    use DatabaseTransactions;

    public function test_attendance_device_pair_mapping_ingest_idempotency_and_revocation(): void
    {
        $this->signInOwner('attendance-main')->assertOk();
        $context = app(TenantContext::class);
        $tenant = $context->tenant();
        $member = $context->membership();
        $this->getJson('/api/attendance/devices')->assertForbidden();
        $override = TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'attendance_machine', 'enabled' => true, 'reason' => 'Attendance fixture']);
        $this->getJson('/api/attendance/devices')->assertOk()->assertJsonCount(0, 'data');
        $settings = ['name' => 'Office fixture', 'model' => 'DS-K1T320EFWX', 'host' => '192.168.1.77', 'port' => 80, 'protocol' => 'http', 'enabled' => true];
        $device = $this->postJson('/api/attendance/devices', $settings)->assertOk()->assertJsonPath('paired', false)->json('ulid');
        $this->getJson('/api/attendance/employees')->assertOk()->assertJsonPath('data.0.ulid', $member->ulid);
        $this->putJson('/api/attendance/devices/'.$device.'/mappings', ['mappings' => [
            ['employee_device_id' => '001001', 'membership_ulid' => $member->ulid],
        ]])->assertOk()->assertJsonPath('mappings.0.employee_device_id', '001001');
        $pair = $this->postJson('/api/attendance/devices/'.$device.'/pair')->assertOk();
        $token = $pair->json('gateway_token');
        $this->assertSame(64, strlen($token));
        $row = AttendanceDevice::query()->where('ulid', $device)->firstOrFail();
        $this->assertSame(hash('sha256', $token), $row->gateway_token_hash);
        $this->assertStringNotContainsString($token, $this->getJson('/api/attendance/devices')->assertOk()->getContent());
        $api = '/api/attendance-gateway/'.$device;
        $header = ['Authorization' => 'Bearer '.$token];
        $identity = ['connection_ok' => true, 'model' => 'DS-K1T320EFWX', 'serial' => 'GATEWAY-FIXTURE-SERIAL'];
        $this->postJson($api.'/heartbeat', $identity, ['Authorization' => 'Bearer '.str_repeat('0', 64)])->assertUnauthorized();
        $this->postJson($api.'/heartbeat', $identity, $header)->assertOk()->assertJsonPath('connection_ok', true);
        $this->postJson($api.'/heartbeat', array_replace($identity, ['serial' => 'FOREIGN-SERIAL']), $header)->assertStatus(409);
        $this->assertLessThanOrEqual(5, abs(now()->getTimestamp() - $row->fresh()->last_connected_at->getTimestamp()));
        $time = now()->subMinute()->toIso8601String();
        $body = ['serial' => $identity['serial'], 'events' => [
            ['event_key' => 'fixture-one', 'employee_device_id' => '001001', 'occurred_at' => $time, 'direction' => 'in'],
            ['event_key' => 'fixture-two', 'employee_device_id' => 'unknown-employee', 'occurred_at' => $time, 'direction' => 'unknown'],
        ]];
        $this->postJson($api.'/events', $body, $header)->assertOk()->assertJsonPath('inserted', 2)->assertJsonPath('unmapped', 1);
        $this->postJson($api.'/events', $body, $header)->assertOk()->assertJsonPath('inserted', 0)->assertJsonPath('duplicates', 2);
        $conflict = $body;
        $conflict['events'][0]['direction'] = 'out';
        $this->postJson($api.'/events', $conflict, $header)->assertStatus(409);
        $this->assertSame(2, AttendanceEvent::query()->where('attendance_device_id', $row->id)->count());
        $this->assertSame($member->id, AttendanceEvent::query()->where('event_key', 'fixture-one')->value('membership_id'));
        $this->assertNull(AttendanceEvent::query()->where('event_key', 'fixture-two')->value('membership_id'));
        $this->getJson('/api/attendance/events?device_ulid='.$device)->assertOk()->assertJsonPath('meta.total', 2);
        // Mapping removal does not mutate the attendance evidence already received.
        $this->putJson('/api/attendance/devices/'.$device.'/mappings', ['mappings' => []])->assertOk()->assertJsonCount(0, 'mappings');
        $this->assertSame($member->id, AttendanceEvent::query()->where('event_key', 'fixture-one')->value('membership_id'));
        $override->update(['enabled' => false]);
        $this->postJson($api.'/events', $body, $header)->assertForbidden();
        $this->getJson('/api/attendance/devices')->assertForbidden();
        $override->update(['enabled' => true]);
        $this->postJson('/api/attendance/devices/'.$device.'/unpair')->assertOk()->assertJsonPath('paired', false);
        $this->postJson($api.'/heartbeat', $identity, $header)->assertUnauthorized();
        $this->assertSame(2, AttendanceEvent::query()->where('attendance_device_id', $row->id)->count());
    }

    public function test_tenant_isolation_and_read_only_permissions(): void
    {
        $this->signInOwner('attendance-tenant-a')->assertOk();
        $tenant = app(TenantContext::class)->tenant();
        $otherMember = app(TenantContext::class)->membership();
        TenantFeatureOverride::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'attendance_machine', 'enabled' => true, 'reason' => 'Tenant A']);
        $data = ['name' => 'Foreign device', 'host' => '192.168.1.77', 'port' => 80, 'protocol' => 'http', 'enabled' => true];
        $foreign = $this->postJson('/api/attendance/devices', $data)->assertOk()->json('ulid');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->signInOwner('attendance-tenant-b')->assertOk();
        $current = app(TenantContext::class)->tenant();
        TenantFeatureOverride::query()->create(['tenant_id' => $current->id, 'feature_key' => 'attendance_machine', 'enabled' => true, 'reason' => 'Tenant B']);
        $this->getJson('/api/attendance/devices')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/attendance/devices/'.$foreign.'/pair')->assertNotFound();
        $own = $this->postJson('/api/attendance/devices', $data)->assertOk()->json('ulid');
        $this->putJson('/api/attendance/devices/'.$own.'/mappings', ['mappings' => [
            ['employee_device_id' => '1001', 'membership_ulid' => $otherMember->ulid],
        ]])->assertUnprocessable();
        $this->restrictCurrentMembershipWithoutPermission('attendance.manage');
        $this->getJson('/api/attendance/devices')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/attendance/devices/'.$own.'/pair')->assertForbidden();
        $this->postJson('/api/attendance/devices', $data)->assertForbidden();
        $this->getJson('/api/attendance/events?device_ulid='.$foreign)->assertOk()->assertJsonPath('meta.total', 0);
    }
}

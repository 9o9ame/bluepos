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

    public function test_cloud_push_is_opt_in_scoped_and_normalized_without_raw_payload_storage(): void
    {
        $this->signInOwner('attendance-cloud')->assertOk();
        $context = app(TenantContext::class);
        $override = TenantFeatureOverride::query()->create(['tenant_id' => $context->tenantId(), 'feature_key' => 'attendance_machine', 'enabled' => true, 'reason' => 'Cloud fixture']);
        $device = $this->postJson('/api/attendance/devices', ['name' => 'Cloud fixture', 'host' => '192.168.0.1', 'port' => 80, 'protocol' => 'http', 'enabled' => true])->assertOk()->json('ulid');
        $base = '/api/attendance/devices/'.$device;
        $this->postJson($base.'/cloud-pair', ['serial' => 'FIXTURE-1'])->assertForbidden();
        config(['attendance.cloud_push_enabled' => true]);
        $this->postJson($base.'/cloud-pair', ['serial' => 'FIXTURE-1'])->assertForbidden();
        $base = 'https://localhost'.$base;
        $pair = $this->postJson($base.'/cloud-pair', ['serial' => 'FIXTURE-1'])->assertOk();
        $path = 'https://localhost'.$pair->json('path');
        $this->putJson($base.'/mappings', ['mappings' => [['membership_ulid' => $context->membership()->ulid, 'employee_device_id' => '001001']]])->assertOk();
        $payload = ['eventType' => 'AccessControllerEvent', 'eventState' => 'active', 'dateTime' => now()->subMinute()->toIso8601String(),
            'AccessControllerEvent' => ['majorEventType' => 5, 'subEventType' => 75, 'serialNo' => 12, 'employeeNoString' => '001001', 'attendanceStatus' => 'checkIn']];
        $this->postJson($path, array_replace($payload, ['eventState' => 'inactive']))->assertOk()->assertJsonPath('inserted', 0);
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('inserted', 1);
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('duplicates', 1);
        $this->assertSame($context->membership()->id, AttendanceEvent::query()->value('membership_id'));
        // The same physical event polled by the local gateway uses an identical key.
        $local = 'https://localhost/api/attendance-gateway/'.$device;
        $bearer = ['Authorization' => 'Bearer '.$this->postJson($base.'/pair')->assertOk()->json('gateway_token')];
        $this->postJson($local.'/heartbeat', ['connection_ok' => true, 'model' => 'Fixture', 'serial' => 'FIXTURE-1'], $bearer)->assertOk();
        require_once dirname(base_path()).'/tools/attendance-gateway/HikvisionEvent.php';
        $event = blueposHikvisionEvent(['major' => 5, 'minor' => 75, 'serialNo' => 12, 'employeeNoString' => '001001', 'time' => $payload['dateTime'], 'attendanceStatus' => 'checkIn'], 'FIXTURE-1');
        $this->postJson($local.'/events', ['serial' => 'FIXTURE-1', 'events' => [$event]], $bearer)->assertOk()->assertJsonPath('duplicates', 1);
        $this->assertStringNotContainsString($path, $this->getJson('/api/attendance/devices')->assertOk()->getContent());
        $override->update(['enabled' => false]);
        $this->postJson($path, $payload)->assertForbidden();
        $override->update(['enabled' => true]);
        $this->postJson($base.'/cloud-unpair')->assertOk();
        $this->postJson($path, $payload)->assertUnauthorized();
        $this->assertSame(1, AttendanceEvent::query()->count());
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

    public function test_ui_stores_encrypted_machine_credentials_and_local_test_and_sync_are_scoped(): void
    {
        $this->signInOwner('attendance-ui')->assertOk();
        $context=app(TenantContext::class);
        $override=TenantFeatureOverride::query()->create(['tenant_id'=>$context->tenantId(),'feature_key'=>'attendance_machine','enabled'=>true,'reason'=>'UI fixture']);
        $settings=['name'=>'Office fixture','model'=>'DS-K1T320EFWX','host'=>'192.168.1.77','port'=>80,'protocol'=>'http','connection_type'=>'local','enabled'=>true,'username'=>'fixture-admin','password'=>'fixture-private-machine-password'];
        $response=$this->postJson('/api/attendance/devices',$settings)->assertOk()->assertJsonPath('credentials_configured',true);
        $this->assertStringNotContainsString($settings['password'],$response->getContent());
        $device=$response->json('ulid'); $base='/api/attendance/devices/'.$device;
        $row=AttendanceDevice::query()->where('ulid',$device)->firstOrFail();
        $this->assertSame($settings['password'],$row->device_credentials['password']);
        $this->assertStringNotContainsString($settings['password'],(string)$row->getRawOriginal('device_credentials'));
        $this->assertStringNotContainsString($settings['password'],$this->getJson('/api/attendance/devices')->assertOk()->getContent());
        $this->postJson($base.'/test-connection')->assertForbidden();
        config(['app.env'=>'local']);
        $this->putJson($base.'/mappings',['mappings'=>[['membership_ulid'=>$context->membership()->ulid,'employee_device_id'=>'001001']]])->assertOk();
        // Exercise the HTTP entry point, real connection/sync orchestration and writer.
        // The actual machine transport is deliberately mocked; no private LAN call in CI.
        $transport=$this->mock(\App\Attendance\LocalHikvisionClient::class);
        $transport->shouldReceive('read')->times(3)->with('http://192.168.1.77:80',['username'=>'fixture-admin','password'=>'fixture-private-machine-password'],'/ISAPI/System/deviceInfo')->andReturn(['raw'=>'','json'=>['DeviceInfo'=>['model'=>'Fixture','serialNumber'=>'UI-SERIAL']]]);
        $transport->shouldReceive('read')->twice()->withArgs(fn($endpoint,$credentials,$path,$payload)=>$endpoint==='http://192.168.1.77:80' && $credentials['username']==='fixture-admin' && $path==='/ISAPI/AccessControl/AcsEvent?format=json' && $payload['AcsEventCond']['major']===5)->andReturn(['raw'=>'','json'=>['AcsEvent'=>['responseStatusStrg'=>'OK','totalMatches'=>1,'InfoList'=>[['major'=>5,'minor'=>75,'serialNo'=>12,'employeeNoString'=>'001001','time'=>now()->subMinute()->toIso8601String(),'attendanceStatus'=>'checkIn']]]]]);
        $this->postJson($base.'/test-connection')->assertOk()->assertJsonPath('serial','UI-SERIAL');
        $sync=$this->postJson($base.'/sync-local');
        $this->assertSame(200,$sync->status(),json_encode($sync->json('error')));
        $sync->assertJsonPath('inserted',1);
        $this->postJson($base.'/sync-local')->assertOk()->assertJsonPath('duplicates',1);
        $this->assertSame($context->membership()->id,AttendanceEvent::query()->where('attendance_device_id',$row->id)->firstOrFail()->membership_id);
        $this->patchJson($base,array_replace($settings,['host'=>'192.168.1.78','username'=>'','password'=>'']))->assertUnprocessable();
        $this->assertSame('192.168.1.77',$row->fresh()->host);
        $pair=$this->postJson($base.'/pair')->assertOk();
        $this->assertStringNotContainsString($settings['password'],$pair->getContent());
        $url='https://localhost/api/attendance-gateway/'.$device.'/configuration';
        $this->getJson($url,['Authorization'=>'Bearer '.str_repeat('0',64)])->assertUnauthorized();
        $auth=['Authorization'=>'Bearer '.$pair->json('gateway_token')];
        $this->getJson($url,$auth)->assertOk()->assertJsonPath('password',$settings['password']);
        $override->update(['enabled'=>false]);
        $this->getJson($url,$auth)->assertForbidden();
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Attendance\AttendanceEventWriter;
use App\Attendance\LocalAttendanceSync;
use App\Attendance\HikvisionCloudNotification;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Security\TenantEntitlementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceGatewayController extends Controller
{
    public function __construct(private readonly TenantEntitlementService $entitlements, private readonly AttendanceEventWriter $writer) {}

    public function configuration(Request $request, string $deviceUlid): \Illuminate\Http\JsonResponse
    {
        abort_unless($request->secure() || app(LocalAttendanceSync::class)->available($request), 403);
        return DB::transaction(function () use ($request, $deviceUlid) {
            $row = $this->authorized($request, $deviceUlid);
            if (!$row->device_credentials) throw new ApiException('ATTENDANCE_CREDENTIALS_REQUIRED', 'Configure the machine credentials in Attendance Machine settings.', 422);
            return response()->json(['host'=>$row->host,'port'=>(int)$row->port,'protocol'=>$row->protocol,'username'=>$row->device_credentials['username'],'password'=>$row->device_credentials['password']])->header('Cache-Control','no-store');
        });
    }

    public function heartbeat(Request $request, string $deviceUlid): array
    {
        return DB::transaction(function () use ($request, $deviceUlid) {
            $row = $this->authorized($request, $deviceUlid);
            $data = $request->validate([
                'connection_ok' => ['required', 'boolean'],
                'model' => ['required_if:connection_ok,true', 'nullable', 'string', 'max:128'],
                'serial' => ['required_if:connection_ok,true', 'nullable', 'string', 'max:128'],
            ]);
            if ($data['connection_ok']) {
                if ($row->reported_serial && ! hash_equals($row->reported_serial, $data['serial'])) {
                    throw new ApiException('ATTENDANCE_DEVICE_CHANGED', 'Device serial changed. Configure the correct device before importing attendance.', 409);
                }
                $row->reported_serial = $data['serial'];
                $row->reported_model = $data['model'];
                $row->last_connected_at = now();
            }
            $row->connection_ok = $data['connection_ok'];
            $row->last_seen_at = now();
            $row->save();

            return ['ok' => true, 'connection_ok' => $row->connection_ok];
        });
    }

    public function ingest(Request $request, string $deviceUlid): array
    {
        return DB::transaction(function () use ($request, $deviceUlid) {
            $row = $this->authorized($request, $deviceUlid);
            $data = $request->validate([
                'serial' => ['required', 'string', 'max:128'], 'events' => ['required', 'array', 'min:1', 'max:200'],
                'events.*.event_key' => ['required', 'string', 'max:128', 'distinct', 'regex:/^[A-Za-z0-9_.:-]+$/D'],
                'events.*.employee_device_id' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_.:@-]+$/D'],
                'events.*.occurred_at' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D'],
                'events.*.direction' => ['required', 'in:in,out,unknown'],
            ]);
            if (! $row->connection_ok || ! $row->reported_serial || ! hash_equals($row->reported_serial, $data['serial']) || ! $row->last_connected_at || $row->last_connected_at->lt(now()->subMinutes(10))) {
                throw new ApiException('ATTENDANCE_CONNECTION_REQUIRED', 'Verify the paired device connection first.', 409);
            }
            $result = $this->writer->write($row, $data['events']);
            $row->last_seen_at = now();
            $row->save();

            return $result;
        });
    }

    public function cloud(Request $request, string $deviceUlid, string $token): array
    {
        abort_unless(config('attendance.cloud_push_enabled') && $request->secure(), 403);
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $token), 401);

        return DB::transaction(function () use ($request, $deviceUlid, $token) {
            $row = AttendanceDevice::query()->where('ulid', $deviceUlid)->with('tenant')->lockForUpdate()->first();
            abort_unless($row && $row->cloud_token_hash && hash_equals($row->cloud_token_hash, hash('sha256', $token)), 401);
            abort_unless($row->enabled && $row->tenant && $this->entitlements->hasFeature($row->tenant, 'attendance_machine'), 403);
            if (! $row->cloud_serial || ($row->reported_serial && ! hash_equals($row->reported_serial, $row->cloud_serial))) {
                throw new ApiException('ATTENDANCE_DEVICE_CHANGED', 'Cloud device serial differs from verified gateway serial.', 409);
            }
            $event = app(HikvisionCloudNotification::class)->parse($request, $row->cloud_serial);
            $result = $event === null ? ['inserted' => 0, 'duplicates' => 0, 'unmapped' => 0] : $this->writer->write($row, [$event]);
            $row->cloud_last_seen_at = now();
            $row->cloud_last_result = $event === null ? 'non_attendance' : ($result['inserted'] ? 'event_received' : 'duplicate');
            $row->save();

            return ['accepted' => true] + $result;
        });
    }

    private function authorized(Request $request, string $deviceUlid): AttendanceDevice
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            abort(401);
        }
        $device = AttendanceDevice::query()->where('ulid', $deviceUlid)->with('tenant')->lockForUpdate()->first();
        if (! $device || ! $device->gateway_token_hash || ! hash_equals($device->gateway_token_hash, hash('sha256', $token))) {
            abort(401);
        }
        if (! $device->enabled || ! $device->tenant || ! $this->entitlements->hasFeature($device->tenant, 'attendance_machine')) {
            abort(403);
        }

        return $device;
    }

}

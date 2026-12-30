<?php

namespace App\Http\Controllers\Api;

use App\Attendance\AttendanceMemberships;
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
    public function __construct(private readonly TenantEntitlementService $entitlements, private readonly AttendanceMemberships $memberships) {}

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
            $result = $this->writeEvents($row, $data['events']);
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
            $result = $event === null ? ['inserted' => 0, 'duplicates' => 0, 'unmapped' => 0] : $this->writeEvents($row, [$event]);
            $row->cloud_last_seen_at = now();
            $row->cloud_last_result = $event === null ? 'non_attendance' : ($result['inserted'] ? 'event_received' : 'duplicate');
            $row->save();

            return ['accepted' => true] + $result;
        });
    }

    private function writeEvents(AttendanceDevice $row, array $events): array
    {
        $mapping = collect($row->employee_mappings ?? [])->keyBy('employee_device_id');
        $members = $this->memberships->eligible((int) $row->tenant_id, (int) $row->branch_id)
            ->whereIn('ulid', $mapping->pluck('membership_ulid')->all())->get(['id', 'ulid'])->keyBy('ulid');
        $existing = AttendanceEvent::query()->where('attendance_device_id', $row->id)->whereIn('event_key', array_column($events, 'event_key'))->get()->keyBy('event_key');
        $inserted = 0;
        $duplicates = 0;
        $unmapped = 0;
        $latest = $row->last_event_at;
        foreach ($events as $event) {
            $time = $this->timestamp($event['occurred_at']);
            $prior = $existing->get($event['event_key']);
            if ($prior) {
                if ($prior->employee_device_id !== $event['employee_device_id'] || ! $prior->occurred_at->equalTo($time) || $prior->direction !== $event['direction']) {
                    throw new ApiException('ATTENDANCE_EVENT_CONFLICT', 'An event reference was reused with different attendance evidence.', 409);
                }
                $duplicates++;

                continue;
            }
            $member = $members->get($mapping->get($event['employee_device_id'])['membership_ulid'] ?? null);
            AttendanceEvent::query()->create([
                'tenant_id' => $row->tenant_id, 'branch_id' => $row->branch_id, 'attendance_device_id' => $row->id,
                'membership_id' => $member?->id, 'event_key' => $event['event_key'], 'employee_device_id' => $event['employee_device_id'],
                // Store second-resolution UTC timestamps to match the physical device event.
                'occurred_at' => $time, 'direction' => $event['direction'], 'received_at' => now(),
            ]);
            $inserted++;
            if (! $member) {
                $unmapped++;
            }
            if (! $latest || $time->gt($latest)) {
                $latest = $time;
            }
        }
        $row->last_event_at = $latest;

        return ['inserted' => $inserted, 'duplicates' => $duplicates, 'unmapped' => $unmapped];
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

    private function timestamp(string $value): CarbonImmutable
    {
        // PHP can normalize impossible dates; reject warnings and require
        // the originally supplied timezone offset. Device clock drift fails closed.
        try {
            $parsed = new \DateTimeImmutable($value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                throw new \RuntimeException;
            }
            $time = CarbonImmutable::instance($parsed)->utc()->startOfSecond();
            if ($time->year < 2000 || $time->gt(now()->addMinutes(10))) {
                throw new \RuntimeException;
            }

            return $time;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['occurred_at' => 'Supply a valid device event timestamp with timezone. Check the device clock.']);
        }
    }
}

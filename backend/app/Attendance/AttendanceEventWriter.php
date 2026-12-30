<?php

namespace App\Attendance;

use App\Exceptions\ApiException;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class AttendanceEventWriter
{
    public function __construct(private readonly AttendanceMemberships $memberships) {}

    public function write(AttendanceDevice $row, array $events): array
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

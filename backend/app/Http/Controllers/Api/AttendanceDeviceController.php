<?php

namespace App\Http\Controllers\Api;

use App\Attendance\AttendanceMemberships;
use App\Authz\PermissionService;
use App\Http\Controllers\Controller;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\BusinessSetting;
use App\Security\AuditLogger;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceDeviceController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly PermissionService $permissions, private readonly AttendanceMemberships $memberships, private readonly AuditLogger $audit) {}

    public function index(): array
    {
        $this->view();

        return ['data' => $this->devices()->orderBy('name')->get()->map(fn ($row) => $this->safe($row))->all()];
    }

    public function employees(Request $request): array
    {
        $this->view();
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $q = trim($data['q'] ?? '');
        $rows = $this->memberships->eligible($this->context->tenantId(), $this->context->branchId())->with('user')
            ->when($q !== '', fn ($query) => $query->where(fn ($filter) => $filter->where('username', 'ilike', '%'.$q.'%')->orWhereHas('user', fn ($u) => $u->where('name', 'ilike', '%'.$q.'%'))))
            ->orderBy('username')->limit(100)->get();

        return ['data' => $rows->map(fn ($member) => ['ulid' => $member->ulid, 'name' => $member->user?->name ?? $member->username, 'username' => $member->username])->all()];
    }

    public function store(Request $request): array
    {
        $this->manage();
        $data = $this->settings($request);
        $data = $this->withCredentials($data);
        $row = AttendanceDevice::query()->create($data + ['tenant_id' => $this->context->tenantId(), 'branch_id' => $this->context->branchId(), 'employee_mappings' => []]);
        $this->log('ATTENDANCE_DEVICE_CREATED', $row);

        return $this->safe($row);
    }

    public function update(Request $request, string $deviceUlid): array
    {
        $this->manage();
        $data = $this->settings($request);

        return DB::transaction(function () use ($deviceUlid, $data) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            $networkChanged = $row->host !== $data['host'] || (int) $row->port !== $data['port'] || $row->protocol !== $data['protocol'];
            $oldCredentials = $row->device_credentials ?? [];
            // Never silently send an existing secret to a newly configured network address.
            if ($networkChanged && !empty($oldCredentials) && (empty($data['username']) || empty($data['password']))) {
                throw ValidationException::withMessages(['password' => 'Re-enter machine credentials when changing its network address.']);
            }
            $data = $this->withCredentials($data, $oldCredentials, $networkChanged);
            $credentialsChanged = ($data['device_credentials'] ?? $oldCredentials) !== $oldCredentials;
            $row->fill($data);
            if ($credentialsChanged) {
                $row->gateway_token_hash = null;
                $row->connection_ok = null;
                $row->last_connected_at = null;
            }
            if ($networkChanged) {
                // Existing gateway may have cached old configuration; require new pairing.
                $row->gateway_token_hash = null;
                $row->cloud_token_hash = null;
                $row->cloud_serial = null;
                $row->cloud_last_seen_at = null;
                $row->cloud_last_result = null;
                $row->connection_ok = null;
                $row->last_connected_at = null;
                $row->last_seen_at = null;
                $row->reported_serial = null;
                $row->reported_model = null;
                $row->local_sync_cursor_at = null;
            }
            $row->save();
            $this->log('ATTENDANCE_DEVICE_UPDATED', $row);

            return $this->safe($row);
        });
    }

    public function pair(string $deviceUlid): JsonResponse
    {
        $this->manage();

        return DB::transaction(function () use ($deviceUlid) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            $token = bin2hex(random_bytes(32));
            $row->gateway_token_hash = hash('sha256', $token);
            $row->connection_ok = null;
            $row->last_seen_at = null;
            $row->last_connected_at = null;
            $row->save();
            $this->log('ATTENDANCE_GATEWAY_PAIRED', $row);

            return response()->json(['device_ulid' => $row->ulid, 'gateway_token' => $token, 'host' => $row->host, 'port' => (int) $row->port, 'protocol' => $row->protocol])->header('Cache-Control','no-store');
        });
    }

    public function unpair(string $deviceUlid): array
    {
        $this->manage();

        return DB::transaction(function () use ($deviceUlid) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            $row->gateway_token_hash = null;
            $row->connection_ok = null;
            $row->save();
            $this->log('ATTENDANCE_GATEWAY_REVOKED', $row);

            return $this->safe($row);
        });
    }

    public function testConnection(Request $request, string $deviceUlid, \App\Attendance\LocalAttendanceSync $service): array
    {
        $this->manage();
        $row=$this->devices()->where('ulid',$deviceUlid)->firstOrFail();
        return $service->run($row,$request,false);
    }

    public function syncLocal(Request $request, string $deviceUlid, \App\Attendance\LocalAttendanceSync $service): array
    {
        $this->manage();
        $row=$this->devices()->where('ulid',$deviceUlid)->firstOrFail();
        $result=$service->run($row,$request,true);
        $this->log('ATTENDANCE_LOCAL_SYNCED',$row);
        return $result;
    }

    public function cloudPair(Request $request, string $deviceUlid): JsonResponse
    {
        $this->manage();
        abort_unless(config('attendance.cloud_push_enabled') && $request->secure(), 403);
        $data = $request->validate(['serial' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_.:-]+$/D']]);

        return DB::transaction(function () use ($deviceUlid, $data) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            if ($row->reported_serial && ! hash_equals($row->reported_serial, $data['serial'])) {
                throw ValidationException::withMessages(['serial' => 'Enter the serial of the already verified machine.']);
            }
            $token = bin2hex(random_bytes(32));
            $row->cloud_token_hash = hash('sha256', $token);
            $row->cloud_serial = $data['serial'];
            $row->cloud_last_seen_at = null;
            $row->cloud_last_result = null;
            $row->save();
            $this->log('ATTENDANCE_CLOUD_PAIRED', $row);

            return response()->json(['path' => '/api/attendance-cloud/'.$row->ulid.'/'.$token, 'protocol' => 'HTTPS'])->header('Cache-Control', 'no-store');
        });
    }

    public function cloudUnpair(string $deviceUlid): array
    {
        $this->manage();

        return DB::transaction(function () use ($deviceUlid) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            $row->cloud_token_hash = null;
            $row->save();
            $this->log('ATTENDANCE_CLOUD_REVOKED', $row);

            return $this->safe($row);
        });
    }

    public function map(Request $request, string $deviceUlid): array
    {
        $this->manage();
        $data = $request->validate([
            'mappings' => ['present', 'array', 'max:1000'],
            'mappings.*' => ['array:employee_device_id,membership_ulid'],
            'mappings.*.employee_device_id' => ['required', 'string', 'max:80', 'distinct', 'regex:/^[A-Za-z0-9_.:@-]+$/D'],
            'mappings.*.membership_ulid' => ['required', 'string', 'size:26', 'distinct'],
        ]);

        return DB::transaction(function () use ($data, $deviceUlid) {
            $row = $this->devices()->where('ulid', $deviceUlid)->lockForUpdate()->firstOrFail();
            $memberUlids = array_column($data['mappings'], 'membership_ulid');
            $allowed = $this->memberships->eligible($this->context->tenantId(), $this->context->branchId())->whereIn('ulid', $memberUlids)->pluck('ulid')->all();
            if (count($allowed) !== count($memberUlids)) {
                throw ValidationException::withMessages(['mappings' => 'Each mapped employee must be active and have access to this exact branch.']);
            }
            $row->employee_mappings = array_values($data['mappings']);
            $row->save();
            $this->log('ATTENDANCE_EMPLOYEE_MAPPING_UPDATED', $row);

            return $this->safe($row);
        });
    }

    public function events(Request $request): array
    {
        $this->view();
        $data = $request->validate(['date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'],
            'device_ulid' => ['nullable', 'string', 'size:26'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $q = AttendanceEvent::query()->forTenant($this->context->tenantId())->where('branch_id', $this->context->branchId())->with(['device' => fn ($device) => $device->where('tenant_id', $this->context->tenantId())->where('branch_id', $this->context->branchId()), 'membership' => fn ($member) => $member->where('tenant_id', $this->context->tenantId())->with('user')]);
        if (! empty($data['device_ulid'])) {
            $q->whereHas('device', fn ($dev) => $dev->where('ulid', $data['device_ulid'])->where('tenant_id', $this->context->tenantId())->where('branch_id', $this->context->branchId()));
        }
        $zone = BusinessSetting::query()->forTenant($this->context->tenantId())->value('timezone') ?? config('app.timezone', 'UTC');
        if (! in_array($zone, timezone_identifiers_list(), true) && $zone !== 'UTC') {
            $zone = 'UTC';
        }
        if (! empty($data['date_from'])) {
            $q->where('occurred_at', '>=', CarbonImmutable::parse($data['date_from'], $zone)->startOfDay()->utc()->toIso8601String());
        }
        if (! empty($data['date_to'])) {
            $q->where('occurred_at', '<', CarbonImmutable::parse($data['date_to'], $zone)->addDay()->startOfDay()->utc()->toIso8601String());
        }
        $page = $q->orderByDesc('occurred_at')->orderByDesc('id')->paginate($data['per_page'] ?? 50);

        return ['data' => $page->getCollection()->map(fn ($event) => [
            'ulid' => $event->ulid, 'device_ulid' => $event->device?->ulid, 'device_name' => $event->device?->name,
            'member_ulid' => $event->membership?->ulid, 'employee_name' => $event->membership?->user?->name ?? $event->membership?->username,
            'employee_device_id' => $event->employee_device_id, 'occurred_at' => $event->occurred_at->toIso8601String(),
            'direction' => $event->direction, 'received_at' => $event->received_at->toIso8601String(),
        ])->all(), 'meta' => ['timezone' => $zone, 'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]];
    }

    private function settings(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'model' => ['nullable', 'string', 'max:100'],
            // No server connection or URL fetch from this untrusted address.
            'host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9.-]+$/D'],
            'connection_type' => ['sometimes','in:local,cloud'], 'username' => ['nullable','string','max:128'], 'password' => ['nullable','string','max:256'],
            'port' => ['required', 'integer', 'between:1,65535'], 'protocol' => ['required', 'in:http,https'], 'enabled' => ['required', 'boolean'],
        ]);
        $data['port'] = (int) $data['port'];

        return $data;
    }

    private function withCredentials(array $data, array $existing = [], bool $reset = false): array
    {
        $username = $data['username'] ?? null;
        $password = $data['password'] ?? null;
        unset($data['username'], $data['password']);
        if ($reset) $existing = [];
        if ($username !== null || $password !== null) {
            if ($username !== null && $username !== ($existing['username'] ?? null) && $password === null) {
                throw ValidationException::withMessages(['password'=>'Enter the password when changing the machine username.']);
            }
            $user = $username ?? ($existing['username'] ?? null);
            $secret = $password ?? ($existing['password'] ?? null);
            if (!is_string($user) || $user === '' || !is_string($secret) || $secret === '') {
                throw ValidationException::withMessages(['password' => 'Enter the machine username and password together.']);
            }
            $data['device_credentials'] = ['username' => $user, 'password' => $secret];
        } elseif ($reset) {
            $data['device_credentials'] = null;
        }
        return $data;
    }

    private function devices()
    {
        return AttendanceDevice::query()->forTenant($this->context->tenantId())->where('branch_id', $this->context->branchId());
    }

    private function view(): void
    {
        abort_unless($this->permissions->can('attendance.view') || $this->permissions->can('attendance.manage'), 403);
    }

    private function manage(): void
    {
        abort_unless($this->permissions->can('attendance.manage'), 403);
    }

    private function safe(AttendanceDevice $row): array
    {
        $mappings = collect($row->employee_mappings ?? []);
        $members = $this->memberships->eligible((int)$row->tenant_id,(int)$row->branch_id)->whereIn('ulid',$mappings->pluck('membership_ulid')->all())->with('user')->get()->keyBy('ulid');
        $publicMappings=$mappings->map(fn($map)=>['membership_ulid'=>$map['membership_ulid'],'employee_device_id'=>$map['employee_device_id'],'employee_name'=>$members->get($map['membership_ulid'])?->user?->name??$members->get($map['membership_ulid'])?->username])->all();
        return ['ulid' => $row->ulid, 'name' => $row->name, 'model' => $row->model, 'host' => $row->host, 'port' => (int) $row->port, 'protocol' => $row->protocol,
            'connection_type' => $row->connection_type ?? 'local', 'credentials_configured' => !empty($row->device_credentials['username']) && !empty($row->device_credentials['password']), 'local_sync_available' => app(\App\Attendance\LocalAttendanceSync::class)->available(request()),
            'cloud_available' => config('attendance.cloud_push_enabled'), 'cloud_paired' => $row->cloud_token_hash !== null, 'cloud_serial' => $row->cloud_serial, 'cloud_last_seen_at' => $row->cloud_last_seen_at?->toIso8601String(), 'cloud_last_result' => $row->cloud_last_result,
            'enabled' => $row->enabled, 'paired' => $row->gateway_token_hash !== null,
            'connection_ok' => $row->connection_ok, 'last_seen_at' => $row->last_seen_at?->toIso8601String(),
            'last_connected_at' => $row->last_connected_at?->toIso8601String(), 'last_event_at' => $row->last_event_at?->toIso8601String(),
            'reported_model' => $row->reported_model, 'reported_serial' => $row->reported_serial, 'mappings' => $publicMappings];
    }

    private function log(string $event, AttendanceDevice $row): void
    {
        $this->audit->record($event, ['resource_type' => 'attendance_device', 'resource_ulid' => $row->ulid]);
    }
}

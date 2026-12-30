<?php

namespace App\Models;

use App\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tenant_id', 'branch_id', 'name', 'model', 'host', 'port', 'protocol', 'enabled', 'gateway_token_hash', 'employee_mappings', 'last_seen_at', 'last_connected_at', 'last_event_at', 'reported_serial', 'reported_model', 'connection_ok', 'device_credentials', 'connection_type', 'local_sync_cursor_at'])]
final class AttendanceDevice extends Model
{
    use Concerns\BelongsToTenant, HasPublicUlid;

    protected $hidden = ['gateway_token_hash', 'cloud_token_hash', 'employee_mappings', 'device_credentials'];

    // PostgreSQL session timezone may differ from PHP; retain explicit offset.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['device_credentials' => 'encrypted:array', 'local_sync_cursor_at' => 'immutable_datetime', 'enabled' => 'boolean', 'employee_mappings' => 'array', 'connection_ok' => 'boolean', 'cloud_last_seen_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime', 'last_connected_at' => 'immutable_datetime', 'last_event_at' => 'immutable_datetime'];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}

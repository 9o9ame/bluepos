<?php

namespace App\Models;

use App\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tenant_id', 'branch_id', 'attendance_device_id', 'membership_id', 'event_key', 'employee_device_id', 'occurred_at', 'direction', 'received_at'])]
final class AttendanceEvent extends Model
{
    use Concerns\BelongsToTenant, HasPublicUlid;

    public $timestamps = false;

    // PostgreSQL session timezone may differ from PHP; retain explicit offset.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime'];
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function device()
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }
}

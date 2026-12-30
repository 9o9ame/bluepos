<?php

namespace App\Models\Platform;

use App\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['service', 'provider', 'credentials', 'enabled', 'verified_at'])]
final class PlatformServiceIntegration extends Model
{
    use HasPublicUlid;

    protected $hidden = ['credentials'];

    // Retain explicit offset when PHP and PostgreSQL sessions use different timezones.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'enabled' => 'boolean', 'verified_at' => 'immutable_datetime'];
    }
}

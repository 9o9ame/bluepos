<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table): void {
            $table->text('device_credentials')->nullable();
            $table->string('connection_type', 20)->default('local');
            $table->timestampTz('local_sync_cursor_at')->nullable();
        });
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('attendance_devices')->whereNotNull('device_credentials')->exists()) {
            throw new \RuntimeException('Attendance device credentials exist; reviewed rollback required.');
        }
        Schema::table('attendance_devices', fn (Blueprint $table) => $table->dropColumn(['device_credentials', 'connection_type', 'local_sync_cursor_at']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->string('cloud_token_hash', 64)->nullable();
            $table->string('cloud_serial', 128)->nullable();
            $table->timestampTz('cloud_last_seen_at')->nullable();
            $table->string('cloud_last_result', 30)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('attendance_devices')->whereNotNull('cloud_token_hash')->exists()) {
            throw new RuntimeException('Active attendance cloud pairing requires reviewed migration.');
        }
        Schema::table('attendance_devices', fn (Blueprint $table) => $table->dropColumn(['cloud_token_hash', 'cloud_serial', 'cloud_last_seen_at', 'cloud_last_result']));
    }
};

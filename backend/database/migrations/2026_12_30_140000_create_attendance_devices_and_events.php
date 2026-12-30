<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_devices', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('model', 100)->nullable();
            $table->string('host', 253);
            $table->unsignedInteger('port')->default(80);
            $table->string('protocol', 8)->default('http');
            $table->boolean('enabled')->default(true);
            $table->string('gateway_token_hash', 64)->nullable();
            $table->jsonb('employee_mappings')->default('[]');
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('last_connected_at')->nullable();
            $table->timestampTz('last_event_at')->nullable();
            $table->string('reported_serial', 128)->nullable();
            $table->string('reported_model', 128)->nullable();
            $table->boolean('connection_ok')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'branch_id']);
        });
        Schema::create('attendance_events', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('attendance_device_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('event_key', 128);
            $table->string('employee_device_id', 80);
            $table->timestampTz('occurred_at');
            $table->string('direction', 12)->default('unknown');
            $table->timestampTz('received_at');
            $table->unique(['attendance_device_id', 'event_key']);
            $table->index(['tenant_id', 'branch_id', 'occurred_at']);
            $table->index(['tenant_id', 'membership_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('attendance_devices')->exists() || DB::table('attendance_events')->exists()) {
            throw new RuntimeException('Attendance data exists; reviewed migration required.');
        }
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('attendance_devices');
    }
};

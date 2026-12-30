<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->text('integration_profiles')->nullable(); // encrypted array; contains no shared provider key
            $table->char('whatsapp_sender_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (DB::table('tenants')->whereNotNull('integration_profiles')->exists()) {
            throw new RuntimeException('Tenant integration profiles exist; reviewed migration required.');
        }
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['integration_profiles', 'whatsapp_sender_hash']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_service_integrations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('service', 40)->unique();
            $table->string('provider', 40);
            $table->text('credentials'); // Laravel encrypted:array, never JSON plaintext
            $table->boolean('enabled')->default(false);
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        if (DB::table('platform_service_integrations')->exists()) {
            throw new RuntimeException('Configured service credentials exist; reviewed migration required.');
        }
        Schema::dropIfExists('platform_service_integrations');
    }
};

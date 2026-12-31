<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_users', function (Blueprint $table): void {
            $table->json('appearance_preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_users', fn (Blueprint $table) => $table->dropColumn('appearance_preferences'));
    }
};

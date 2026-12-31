<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('party_profiles', function (Blueprint $table): void {
            $table->decimal('commission_percent', 12, 8)->nullable();
        });
        Schema::table('sales', function (Blueprint $table): void {
            $table->decimal('commission_percent', 12, 8)->nullable();
        });
        DB::statement('ALTER TABLE party_profiles ADD CONSTRAINT party_profiles_commission_percent_check CHECK (commission_percent BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_commission_percent_check CHECK (commission_percent BETWEEN 0 AND 100)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_commission_percent_check');
        DB::statement('ALTER TABLE party_profiles DROP CONSTRAINT party_profiles_commission_percent_check');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('commission_percent'));
        Schema::table('party_profiles', fn (Blueprint $table) => $table->dropColumn('commission_percent'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['inventory_opening_balance_lines', 'inventory_adjustment_lines', 'inventory_stock_take_lines'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->jsonb('lot_inputs')->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereNotNull('lot_inputs')->exists()) {
                throw new RuntimeException('Recorded inventory lot selections must not be discarded.');
            }
        }
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('lot_inputs'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['sale_return_lines', 'purchase_return_lines'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->jsonb('lot_inputs')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['sale_return_lines', 'purchase_return_lines'] as $name) {
            if (DB::table($name)->whereNotNull('lot_inputs')->exists()) {
                throw new RuntimeException('Recorded lot return selections must not be discarded.');
            }
        }
        foreach (['sale_return_lines', 'purchase_return_lines'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('lot_inputs'));
        }
    }
};

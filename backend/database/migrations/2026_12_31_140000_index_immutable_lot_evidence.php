<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Unactivated products can have very large histories; the safety
        // existence probe must not scan their non-lot stock movements.
        DB::statement('CREATE INDEX stock_movements_lot_evidence_scope ON stock_movements (tenant_id, warehouse_id, product_id, id) WHERE lot_allocations IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_lot_evidence_scope');
    }
};

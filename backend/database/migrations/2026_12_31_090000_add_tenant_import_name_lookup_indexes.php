<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Non-unique: existing same-name rows are legitimate historical data.
        // No rows are updated, merged or removed.
        foreach (['products', 'accounts', 'customers', 'suppliers'] as $table) {
            DB::statement("CREATE INDEX {$table}_tenant_import_name_idx ON {$table} (tenant_id, upper(btrim(regexp_replace(name, '[[:space:]]+', ' ', 'g'))))");
        }
    }

    public function down(): void
    {
        foreach (['products', 'accounts', 'customers', 'suppliers'] as $table) {
            DB::statement("DROP INDEX IF EXISTS {$table}_tenant_import_name_idx");
        }
    }
};

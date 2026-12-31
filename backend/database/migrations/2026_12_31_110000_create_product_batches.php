<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_batches', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('batch_number', 100)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity', 20, 6)->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'warehouse_id', 'product_id', 'expiry_date']);
        });
        DB::statement("ALTER TABLE product_batches ADD CONSTRAINT product_batches_known_identity CHECK (batch_number IS NOT NULL OR expiry_date IS NOT NULL)");
        DB::statement("ALTER TABLE product_batches ADD CONSTRAINT product_batches_nonnegative CHECK (quantity >= 0)");
        DB::statement("CREATE UNIQUE INDEX product_batches_identity_unique ON product_batches (tenant_id, warehouse_id, product_id, batch_number, expiry_date) NULLS NOT DISTINCT");
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->jsonb('lot_allocations')->nullable();
        });
        Schema::table('stock_balances', function (Blueprint $table) {
            $table->foreignId('lot_activation_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_movements')->whereNotNull('lot_allocations')->exists()
            || DB::table('product_batches')->exists()
            || DB::table('stock_balances')->whereNotNull('lot_activation_movement_id')->exists()) {
            throw new RuntimeException('Lot tracking evidence exists; destructive rollback is not permitted.');
        }
        Schema::table('stock_balances', fn (Blueprint $table) => $table->dropConstrainedForeignId('lot_activation_movement_id'));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropColumn('lot_allocations'));
        Schema::dropIfExists('product_batches');
    }
};

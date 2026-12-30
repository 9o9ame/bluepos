<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Old invoices deliberately remain undated: current customer terms
        // are not evidence of the historical agreed due date.
        Schema::table('sales', function (Blueprint $table): void {
            $table->date('due_date')->nullable();
        });

        Schema::create('invoice_voucher_allocations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // A draft voucher may replace its lines. Posted journal lines
            // cannot be removed through the existing voucher workflow.
            $table->foreignId('journal_line_id')->constrained('journal_lines')->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->foreignId('purchase_invoice_id')->nullable()->constrained('purchase_invoices')->restrictOnDelete();
            $table->decimal('amount', 20, 4);
            $table->timestamps();
            $table->unique(['journal_line_id', 'sale_id']);
            $table->unique(['journal_line_id', 'purchase_invoice_id']);
            $table->index(['tenant_id', 'branch_id', 'sale_id']);
            $table->index(['tenant_id', 'branch_id', 'purchase_invoice_id']);
        });
        DB::statement('ALTER TABLE invoice_voucher_allocations ADD CONSTRAINT iva_one_invoice CHECK (num_nonnulls(sale_id,purchase_invoice_id) = 1)');
        DB::statement('ALTER TABLE invoice_voucher_allocations ADD CONSTRAINT iva_positive_amount CHECK (amount > 0)');
    }

    public function down(): void
    {
        // Never silently discard allocation evidence from a used installation.
        if (DB::table('invoice_voucher_allocations')->exists() || DB::table('sales')->whereNotNull('due_date')->exists()) {
            throw new RuntimeException('Invoice allocation or due-date evidence exists; rollback requires a reviewed migration.');
        }
        Schema::dropIfExists('invoice_voucher_allocations');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('due_date'));
    }
};

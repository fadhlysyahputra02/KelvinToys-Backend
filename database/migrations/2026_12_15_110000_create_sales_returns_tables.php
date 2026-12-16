<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('return_pending_inspection_stock')
                ->default(0)
                ->after('unsellable_stock');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('stock_bucket', 40)->default('sellable')->change();
        });

        Schema::create('sales_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('return_number', 64)->unique();
            $table->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('sales_owner_id')->index();
            $table->string('sales_owner_name_snapshot', 255)->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('customer_type', 32);
            $table->string('customer_name_snapshot', 255);
            $table->string('reason', 500);
            $table->text('notes')->nullable();
            $table->string('status', 32)->default('posted');
            $table->string('inspection_status', 32)->default('pending');
            $table->string('refund_status', 32)->default('pending');
            $table->decimal('gross_return_total', 15, 2);
            $table->decimal('discount_allocated_total', 15, 2);
            $table->decimal('refund_due', 15, 2);
            $table->decimal('refund_paid', 15, 2)->default('0.00');
            $table->decimal('cost_reversal_total', 15, 2);
            $table->unsignedInteger('total_returned_pieces');
            $table->unsignedInteger('total_inspected_pieces')->default(0);
            $table->unsignedInteger('total_sellable_restored_pieces')->default(0);
            $table->unsignedInteger('total_unsellable_pieces')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->index(['sale_id', 'posted_at']);
            $table->index(['sales_owner_id', 'posted_at']);
        });

        Schema::create('sales_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('item_code_snapshot', 64);
            $table->string('product_name_snapshot', 255);
            $table->unsignedInteger('sold_pieces');
            $table->unsignedInteger('returned_pieces');
            $table->unsignedInteger('inspected_pieces')->default(0);
            $table->unsignedInteger('sellable_restored_pieces')->default(0);
            $table->unsignedInteger('unsellable_pieces')->default(0);
            $table->decimal('gross_return_amount', 15, 2);
            $table->decimal('discount_allocated', 15, 2);
            $table->decimal('net_refund_amount', 15, 2);
            $table->decimal('unit_cost_snapshot', 15, 2);
            $table->decimal('cost_reversal_amount', 15, 2);
            $table->timestamp('created_at')->nullable();

            $table->index(['sale_item_id', 'sales_return_id']);
        });

        Schema::create('sales_return_refunds', function (Blueprint $table): void {
            $table->id();
            $table->string('refund_number', 64)->unique();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->restrictOnDelete()->unique();
            $table->string('refund_method', 32);
            $table->decimal('amount_total', 15, 2);
            $table->decimal('cash_amount', 15, 2);
            $table->decimal('transfer_amount', 15, 2);
            $table->string('transfer_reference', 128)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('settled_at');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sales_return_inspections', function (Blueprint $table): void {
            $table->id();
            $table->string('inspection_number', 64)->unique();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->restrictOnDelete();
            $table->text('notes');
            $table->foreignId('inspected_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('inspected_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['sales_return_id', 'inspected_at']);
        });

        Schema::create('sales_return_inspection_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_return_inspection_id')->constrained('sales_return_inspections')->cascadeOnDelete();
            $table->foreignId('sales_return_item_id')->constrained('sales_return_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('sellable_pieces')->default(0);
            $table->unsignedInteger('unsellable_pieces')->default(0);
            $table->string('condition_notes', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_return_inspection_items');
        Schema::dropIfExists('sales_return_inspections');
        Schema::dropIfExists('sales_return_refunds');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('return_pending_inspection_stock');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('finalized_at')->nullable()->after('cancelled_at')->index();
            $table->foreignId('finalized_by')->nullable()->after('finalized_at')->constrained('users');
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('sale_number', 40)->unique();
            $table->foreignId('order_id')->unique()->constrained('orders');
            $table->foreignId('sales_owner_id')->constrained('users');
            $table->foreignId('finalized_by')->constrained('users');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->string('customer_type', 16);
            $table->string('customer_name_snapshot', 255);
            $table->decimal('gross_total', 18, 2);
            $table->decimal('discount_total', 18, 2);
            $table->decimal('net_total', 18, 2);
            $table->decimal('cost_total', 18, 2);
            $table->decimal('gross_profit', 18, 2);
            $table->string('payment_method', 24)->index();
            $table->decimal('transfer_amount', 18, 2);
            $table->decimal('cash_tendered', 18, 2);
            $table->decimal('cash_applied', 18, 2);
            $table->decimal('change_amount', 18, 2);
            $table->string('transfer_reference', 120)->nullable();
            $table->timestamp('paid_at')->index();
            $table->timestamp('finalized_at')->index();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['sales_owner_id', 'finalized_at']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items');
            $table->foreignId('product_id')->constrained('products');
            $table->string('item_code_snapshot', 64);
            $table->string('product_name_snapshot', 255);
            $table->unsignedInteger('input_quantity');
            $table->string('input_unit', 16);
            $table->unsignedInteger('snapshot_pieces_per_box');
            $table->unsignedBigInteger('total_pieces');
            $table->decimal('unit_price_snapshot', 15, 2);
            $table->decimal('gross_line_amount', 18, 2);
            $table->decimal('discount_amount', 18, 2);
            $table->decimal('net_line_amount', 18, 2);
            $table->decimal('unit_cost_snapshot', 15, 2);
            $table->decimal('line_cost_total', 18, 2);
            $table->decimal('line_gross_profit', 18, 2);
            $table->timestamps();
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->string('payment_method', 24);
            $table->decimal('transfer_amount', 18, 2);
            $table->decimal('cash_tendered', 18, 2);
            $table->decimal('cash_applied', 18, 2);
            $table->decimal('change_amount', 18, 2);
            $table->string('transfer_reference', 120)->nullable();
            $table->timestamp('paid_at');
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finalized_by');
            $table->dropColumn('finalized_at');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->string('status', 24)->index();
            $table->foreignId('owner_id')->constrained('users');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->string('customer_type', 16);
            $table->string('customer_name_snapshot', 255);
            $table->decimal('total_amount', 18, 2)->default('0.00');
            $table->string('notes', 500)->nullable();
            $table->string('revision_reason', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('confirmed_at')->nullable()->index();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('last_revised_at')->nullable();
            $table->foreignId('last_revised_by')->nullable()->constrained('users');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['owner_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->string('item_code_snapshot', 64);
            $table->string('product_name_snapshot', 255);
            $table->unsignedInteger('input_quantity');
            $table->string('input_unit', 16);
            $table->unsignedInteger('snapshot_pieces_per_box');
            $table->unsignedBigInteger('total_pieces');
            $table->decimal('unit_price_snapshot', 15, 2);
            $table->decimal('line_total', 18, 2);
            $table->timestamps();

            $table->unique(['order_id', 'product_id'], 'order_items_order_product_unique');
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('owner_id')->constrained('users');
            $table->unsignedBigInteger('reserved_pieces');
            $table->string('status', 24)->index();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users');
            $table->string('release_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number', 40)->unique();
            $table->string('type', 32)->index();
            $table->string('idempotency_key', 128)->unique();
            $table->string('payload_hash', 64);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('stock_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_receipt_id')->constrained('stock_receipts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->unsignedInteger('input_quantity');
            $table->string('input_unit', 16);
            $table->unsignedInteger('snapshot_pieces_per_box');
            $table->unsignedBigInteger('total_pieces');
            $table->decimal('unit_cost_piece', 15, 2);
            $table->decimal('line_total_cost', 18, 2);
            $table->boolean('set_as_latest_cost')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['stock_receipt_id', 'product_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products');
            $table->string('movement_type', 32)->index();
            $table->bigInteger('quantity_delta');
            $table->bigInteger('balance_before');
            $table->bigInteger('balance_after');
            $table->string('reference_type', 64);
            $table->unsignedBigInteger('reference_id');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('notes', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('product_cost_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products');
            $table->decimal('cost_before', 15, 2)->nullable();
            $table->decimal('cost_after', 15, 2);
            $table->string('change_source', 32)->index();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_cost_histories');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_receipt_items');
        Schema::dropIfExists('stock_receipts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_operations', function (Blueprint $table) {
            $table->id();
            $table->string('operation_number', 40)->unique();
            $table->string('operation_type', 32)->index();
            $table->foreignId('product_id')->constrained('products');
            $table->string('stock_bucket', 24)->nullable()->index();
            $table->unsignedInteger('input_quantity')->nullable();
            $table->string('input_unit', 16)->nullable();
            $table->unsignedInteger('snapshot_pieces_per_box')->nullable();
            $table->unsignedBigInteger('total_pieces');
            $table->bigInteger('counted_physical_qty')->nullable();
            $table->bigInteger('system_balance_before')->nullable();
            $table->bigInteger('system_balance_after')->nullable();
            $table->bigInteger('delta_pieces')->nullable();
            $table->boolean('no_op')->default(false);
            $table->string('reason', 500);
            $table->string('external_reference', 120)->nullable();
            $table->unsignedBigInteger('correction_of_operation_id')->nullable()->index();
            $table->string('idempotency_key', 128)->unique();
            $table->string('payload_hash', 64);
            $table->foreignId('actor_id')->constrained('users');
            $table->timestamp('posted_at')->index();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_operations');
    }
};

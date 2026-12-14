<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('inventory_revision')->default(1)->after('version');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('hold_revision')->default(1)->after('version');
        });

        Schema::create('stock_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('owner_id')->constrained('users');
            $table->unsignedBigInteger('held_pieces');
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('hold_revision')->default(1);
            $table->timestamp('expires_at')->index();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['product_id', 'status', 'expires_at'], 'stock_holds_product_active_idx');
            $table->index(['order_id', 'status'], 'stock_holds_order_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_holds');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('hold_revision');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('inventory_revision');
        });
    }
};

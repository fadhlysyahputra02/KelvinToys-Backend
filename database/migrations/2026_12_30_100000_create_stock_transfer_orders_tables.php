<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
/** Rombak gudang luar 2026-12-30. Resumable: semua langkah dijaga hasTable/hasColumn/hasIndex. */
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('product_stock_locations','transfer_reserved_pieces')) {
   Schema::table('product_stock_locations',fn(Blueprint $t)=>$t->bigInteger('transfer_reserved_pieces')->default(0));
  }
  if (!Schema::hasTable('stock_transfer_orders')) {
   Schema::create('stock_transfer_orders',function(Blueprint $t){
    $t->id(); $t->foreignId('store_id')->constrained('stores')->restrictOnDelete();
    $t->string('type',32)->index(); $t->string('status',32)->index();
    $t->foreignId('from_stock_location_id')->nullable()->constrained('stock_locations')->restrictOnDelete();
    $t->foreignId('to_stock_location_id')->constrained('stock_locations')->restrictOnDelete();
    $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
    $t->foreignId('handed_over_by')->nullable()->constrained('users')->nullOnDelete();
    $t->timestamp('handed_over_at')->nullable();
    $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
    $t->timestamp('received_at')->nullable();
    $t->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
    $t->timestamp('cancelled_at')->nullable();
    $t->string('note')->nullable(); $t->string('idempotency_key')->nullable();
    $t->string('payload_hash',64)->nullable(); $t->timestamps();
    $t->unique(['created_by','idempotency_key'],'transfer_orders_actor_idem_unique');
    $t->index(['store_id','status','id'],'transfer_orders_store_status_idx');
    $t->index(['from_stock_location_id','status'],'transfer_orders_from_status_idx');
    $t->index(['to_stock_location_id','status'],'transfer_orders_to_status_idx');
   });
  }
  if (!Schema::hasTable('stock_transfer_order_items')) {
   Schema::create('stock_transfer_order_items',function(Blueprint $t){
    $t->id(); $t->foreignId('stock_transfer_order_id')->constrained('stock_transfer_orders')->cascadeOnDelete();
    $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
    $t->string('item_code_snapshot',64); $t->string('product_name_snapshot');
    $t->unsignedBigInteger('planned_pieces');
    $t->unsignedBigInteger('handed_over_pieces')->nullable();
    $t->unsignedBigInteger('received_pieces')->nullable();
    $t->string('discrepancy_note')->nullable(); $t->timestamps();
    $t->unique(['stock_transfer_order_id','product_id'],'transfer_order_items_unique');
   });
  }
 }
 public function down(): void {
  Schema::dropIfExists('stock_transfer_order_items');
  Schema::dropIfExists('stock_transfer_orders');
  if (Schema::hasColumn('product_stock_locations','transfer_reserved_pieces')) {
   Schema::table('product_stock_locations',fn(Blueprint $t)=>$t->dropColumn('transfer_reserved_pieces'));
  }
 }
};

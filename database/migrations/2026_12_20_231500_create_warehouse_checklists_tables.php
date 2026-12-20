<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checklist pengambilan barang di gudang untuk pesanan yang sudah
 * terkonfirmasi (confirmed) atau sudah final/lunas (finalized).
 *
 * Satu checklist per pesanan (unique order_id). Baris item menyimpan
 * snapshot barang + qty dari order_items agar checklist tetap terbaca
 * walau pesanan direvisi (revisi mengganti baris order_items); item
 * dicocokkan ulang per product_id oleh WarehouseChecklistService dan
 * centangnya direset bila qty/satuan berubah.
 *
 * checked_by/completed_by nullOnDelete: atribusi dijaga oleh aturan
 * hapus akun gudang (akun berriwayat hanya dinonaktifkan), foreign key
 * ini hanya pengaman terakhir agar penghapusan user tidak gagal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique('order_id', 'warehouse_checklists_order_unique');
            $table->index(['store_id', 'status'], 'warehouse_checklists_store_status_idx');
        });

        Schema::create('warehouse_checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('warehouse_checklist_id')
                ->constrained('warehouse_checklists')
                ->cascadeOnDelete();
            // Referensi lunak ke baris pesanan saat snapshot dibuat; revisi
            // pesanan menghapus baris lama, jadi tidak memakai foreign key.
            $table->unsignedBigInteger('order_item_id')->nullable();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('item_code_snapshot');
            $table->string('product_name_snapshot');
            $table->unsignedInteger('input_quantity');
            $table->string('input_unit', 16);
            $table->unsignedInteger('snapshot_pieces_per_box');
            $table->unsignedInteger('total_pieces');
            $table->boolean('is_checked')->default(false);
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['warehouse_checklist_id', 'product_id'],
                'warehouse_checklist_items_checklist_product_unique',
            );
            $table->index('store_id', 'warehouse_checklist_items_store_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_checklist_items');
        Schema::dropIfExists('warehouse_checklists');
    }
};

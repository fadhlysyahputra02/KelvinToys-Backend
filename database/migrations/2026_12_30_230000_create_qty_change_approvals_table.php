<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persetujuan perubahan qty admin gudang (2026-12-30): berapapun
 * perubahan qty oleh admin gudang (koreksi Edit Qty, selisih
 * checklist penerimaan supplier, selisih checklist penyerahan
 * mutasi) wajib disetujui admin utama dulu; stok belum berubah
 * selama pengajuan menunggu. `pending_key` unik menjaga tidak ada
 * dua pengajuan menunggu untuk item/transfer yang sama (di-null-kan
 * saat sudah direview, MySQL/SQLite mengizinkan banyak NULL).
 * Resumable: dijaga hasTable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('qty_change_approvals')) {
            return;
        }

        Schema::create('qty_change_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $t->string('type', 32)->index();
            $t->string('status', 16)->default('pending')->index();
            $t->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->foreignId('stock_transfer_order_id')->nullable()->constrained('stock_transfer_orders')->nullOnDelete();
            $t->bigInteger('quantity_before')->nullable();
            $t->bigInteger('quantity_requested')->nullable();
            $t->json('items')->nullable();
            $t->string('reason', 500);
            $t->string('review_note', 500)->nullable();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('pending_key')->nullable()->unique();
            $t->timestamps();
            $t->index(['store_id', 'status', 'id'], 'qty_approvals_store_status_idx');
            $t->index(['requested_by', 'status', 'id'], 'qty_approvals_requester_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qty_change_approvals');
    }
};

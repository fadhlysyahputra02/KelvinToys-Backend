<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifikasi dalam aplikasi per pengguna (admin & sales) per toko.
 *
 * Satu baris per penerima: broadcast realtime hanya pengingat, sumber
 * kebenaran daftar/badge adalah tabel ini. `dedupe_key` unik per
 * penerima membuat retry/idempotency pemicu tidak menggandakan
 * notifikasi yang sama. Notifikasi penerima ikut terhapus bila akunnya
 * dihapus permanen (cascade), sedangkan target (pesanan/retur/barang)
 * hanya referensi lunak agar riwayat tetap terbaca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('title');
            $table->text('body');
            $table->string('target_type', 64)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_path')->nullable();
            $table->string('dedupe_key', 191)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'dedupe_key'], 'app_notifications_user_dedupe_unique');
            $table->index(['user_id', 'read_at'], 'app_notifications_user_read_idx');
            $table->index('store_id', 'app_notifications_store_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_notifications');
    }
};

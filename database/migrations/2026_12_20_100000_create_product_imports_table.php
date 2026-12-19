<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat import barang dari Excel/CSV per toko.
 *
 * Satu baris per sesi import: menjadi kunci idempotensi terhadap klik
 * ganda / retry jaringan (idempotency_key unik per toko+admin) sekaligus
 * menyimpan ringkasan dan laporan per baris hasil import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 128);
            $table->string('payload_hash', 64);
            $table->string('mode', 32);
            $table->string('file_name');
            $table->string('status', 32)->default('processing')->index();
            $table->json('summary')->nullable();
            $table->json('rows')->nullable();
            $table->timestamps();

            $table->unique(
                ['store_id', 'actor_id', 'idempotency_key'],
                'product_imports_store_actor_key_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
    }
};

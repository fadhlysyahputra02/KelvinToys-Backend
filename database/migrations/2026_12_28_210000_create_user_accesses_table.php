<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun karyawan multi-akses.
 *
 * Satu akun karyawan boleh memegang lebih dari satu akses lapangan
 * sekaligus: `sales`, `warehouse` (gudang lama/lokasi store), dan
 * `admin_gudang` (gudang luar terikat `users.stock_location_id`).
 *
 * Desain backward-compatible:
 * - Akses disimpan di pivot `user_accesses` (satu baris per akses),
 *   unik per (user_id, access). Administrator TIDAK masuk pivot:
 *   akses admin utama tetap ditentukan `users.role = administrator`.
 * - `users.role` dipertahankan sebagai role utama karyawan (prioritas
 *   sales > warehouse > admin_gudang) agar aplikasi lama yang membaca
 *   satu role tetap jalan. Otorisasi endpoint memakai pivot, bukan
 *   role utama, sehingga mencabut satu akses langsung berlaku pada
 *   request berikutnya tanpa mencabut sesi/akses lain.
 * - Migrasi ini mem-backfill pivot dari role tunggal lama
 *   (sales/warehouse/admin_gudang). Akun lama yang belum ter-backfill
 *   (mis. dibuat jalur lama sebelum pivot ada) tetap dikenali aplikasi
 *   lewat fallback role tunggal di model User.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Resumable: bila percobaan sebelumnya gagal setelah tabel
        // terbuat (DDL MySQL implicit-commit), migrate ulang tidak
        // gagal di create dan backfill insertOrIgnore di bawah
        // melengkapi pivot yang belum masuk.
        if (! Schema::hasTable('user_accesses')) {
            Schema::create('user_accesses', function (Blueprint $table) {
                $table->id();
                // Akun karyawan yang dihapus permanen ikut menghapus
                // pivot-nya; riwayat transaksi dijaga aturan hapus akun
                // (berriwayat hanya dinonaktifkan), bukan FK ini.
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('access', 32);
                $table->timestamps();

                $table->unique(['user_id', 'access'], 'user_accesses_user_access_unique');
                $table->index(['access', 'user_id'], 'user_accesses_access_user_idx');
            });
        }

        $now = now();

        DB::table('users')
            ->whereIn('role', ['sales', 'warehouse', 'admin_gudang'])
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($now): void {
                $rows = [];
                foreach ($users as $user) {
                    $rows[] = [
                        'user_id' => $user->id,
                        'access' => $user->role,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($rows !== []) {
                    DB::table('user_accesses')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        // Rollback membuang akses tambahan; tiap akun kembali ke role
        // utamanya di users.role (akses lain hilang, bukan tersimpan).
        Schema::dropIfExists('user_accesses');
    }
};

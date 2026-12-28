<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Deteksi riwayat akun karyawan untuk aturan hapus akun.
 *
 * Daftar ini gabungan referensi riwayat sales dan gudang: akun
 * multi-akses bisa punya riwayat dari akses mana pun, jadi endpoint
 * hapus mana pun (sales lama, gudang lama, karyawan baru) wajib
 * memeriksa semuanya sebelum menghapus permanen. Mencakup seluruh
 * foreign key ke `users` yang bersifat restrict (menghapus user
 * ditolak database), kolom referensi user tanpa foreign key
 * (`sales_returns.sales_owner_id`), dan atribusi aktor yang foreign
 * key-nya nullOnDelete tetapi tidak boleh hilang (audit log,
 * checklist gudang).
 *
 * Sengaja TIDAK dihitung sebagai riwayat:
 * - `audit_logs.target_id` (mis. audit `employee.created`): foreign
 *   key nullOnDelete dan snapshot nama/username tersimpan di
 *   `changes`; kalau dihitung, akun yang dibuat lewat API tidak
 *   akan pernah bisa dihapus permanen.
 * - `personal_access_tokens`, `sessions`, `app_notifications`, dan
 *   `user_accesses`: hanya sesi/notifikasi/akses akun itu sendiri,
 *   dicabut atau ikut terhapus (cascade) pada kedua jalur hapus.
 */
class UserAccountHistory
{
    /**
     * @var array<string, list<string>>
     */
    private const REFERENCES = [
        'orders' => ['owner_id', 'confirmed_by', 'last_revised_by', 'cancelled_by', 'finalized_by'],
        'sales' => ['sales_owner_id', 'finalized_by'],
        'sale_payments' => ['recorded_by'],
        'sales_returns' => ['sales_owner_id', 'created_by'],
        'sales_return_refunds' => ['recorded_by'],
        'sales_return_inspections' => ['inspected_by'],
        'stock_reservations' => ['owner_id', 'released_by'],
        'stock_holds' => ['owner_id'],
        'stock_receipts' => ['created_by'],
        'stock_movements' => ['actor_id'],
        'stock_operations' => ['actor_id'],
        'product_cost_histories' => ['actor_id'],
        'product_imports' => ['actor_id'],
        'warehouse_checklists' => ['completed_by'],
        'warehouse_checklist_items' => ['checked_by'],
        'idempotency_keys' => ['actor_id'],
        'audit_logs' => ['actor_id'],
    ];

    public static function hasHistory(int $userId): bool
    {
        foreach (self::REFERENCES as $table => $columns) {
            $exists = DB::table($table)
                ->where(function ($query) use ($columns, $userId): void {
                    foreach ($columns as $column) {
                        $query->orWhere($column, $userId);
                    }
                })
                ->exists();

            if ($exists) {
                return true;
            }
        }

        return false;
    }
}

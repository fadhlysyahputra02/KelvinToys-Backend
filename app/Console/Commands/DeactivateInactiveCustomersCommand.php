<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Customer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Nonaktifkan otomatis customer yang sudah lebih dari 15 hari tidak
 * bertransaksi.
 *
 * Patokannya transaksi TERAKHIR, bukan jumlah riwayat: customer yang
 * dulu sering beli tetap dinonaktifkan bila penjualan final terakhirnya
 * sudah > 15 hari lalu. Customer yang belum pernah beli dinonaktifkan
 * bila sudah > 15 hari sejak dibuat (created_at). Tepat 15 hari belum
 * dinonaktifkan (harus lebih dari 15 hari).
 *
 * Hanya penjualan final yang tercatat di tabel `sales` (hasil
 * finalisasi) yang dihitung; pesanan draft/confirmed/batal tidak
 * dihitung. Penjualan harus satu toko dengan customer (store_id sama)
 * agar transaksi toko lain tidak menahan penonaktifan.
 *
 * Customer yang sudah nonaktif tidak diubah. Setiap penonaktifan
 * menaikkan `version` (konsisten dengan penonaktifan manual) dan
 * dicatat di audit log dengan aktor null (sistem/scheduler).
 */
class DeactivateInactiveCustomersCommand extends Command
{
    protected $signature = 'app:deactivate-inactive-customers';

    protected $description = 'Nonaktifkan customer aktif yang penjualan final terakhirnya (atau pembuatannya, bila belum pernah beli) sudah lebih dari 15 hari lalu';

    public const INACTIVE_AFTER_DAYS = 15;

    public function handle(): int
    {
        $cutoff = now()->subDays(self::INACTIVE_AFTER_DAYS);
        $deactivated = 0;

        Customer::withoutGlobalScopes()
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(200, function ($customers) use ($cutoff, &$deactivated): void {
                foreach ($customers as $customer) {
                    if ($this->deactivateIfInactive((int) $customer->id, $cutoff)) {
                        $deactivated++;
                    }
                }
            });

        $this->info("Deactivated {$deactivated} inactive customers.");

        return self::SUCCESS;
    }

    private function deactivateIfInactive(int $customerId, Carbon $cutoff): bool
    {
        return DB::transaction(function () use ($customerId, $cutoff): bool {
            $customer = Customer::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($customerId);

            if ($customer === null || ! $customer->is_active) {
                return false;
            }

            // Penjualan final terakhir customer ini di tokonya sendiri.
            $lastSaleAt = DB::table('sales')
                ->where('store_id', $customer->store_id)
                ->where('customer_id', $customer->id)
                ->max('finalized_at');

            if ($lastSaleAt !== null) {
                // Pernah beli: patokan transaksi terakhir, seberapa pun
                // banyak riwayat sebelumnya.
                if (Carbon::parse((string) $lastSaleAt)->greaterThanOrEqualTo($cutoff)) {
                    return false;
                }
                $reason = 'no_transaction_for_over_15_days';
            } else {
                // Belum pernah beli: patokan tanggal customer dibuat.
                if ($customer->created_at === null || $customer->created_at->greaterThanOrEqualTo($cutoff)) {
                    return false;
                }
                $reason = 'never_purchased_for_over_15_days';
            }

            $customer->is_active = false;
            $customer->version = ((int) $customer->version) + 1;
            $customer->save();

            AuditLog::withoutGlobalScopes()->create([
                'store_id' => $customer->store_id,
                'actor_id' => null,
                'target_id' => null,
                'target_type' => 'customer',
                'entity_id' => $customer->id,
                'action' => 'customer.auto_deactivated',
                'changes' => [
                    'before' => ['is_active' => true],
                    'after' => ['is_active' => false],
                    'reason' => $reason,
                    'inactive_after_days' => self::INACTIVE_AFTER_DAYS,
                    'last_sale_at' => $lastSaleAt !== null
                        ? Carbon::parse((string) $lastSaleAt)->toIso8601String()
                        : null,
                    'customer_created_at' => $customer->created_at?->toIso8601String(),
                ],
                'ip_address' => null,
                'user_agent' => null,
            ]);

            return true;
        });
    }
}

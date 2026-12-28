<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hard delete permanen barang, termasuk yang sudah punya stok dan
 * riwayat transaksi.
 *
 * Riwayat (pesanan, penjualan/invoice, retur, checklist, mutasi stok,
 * penerimaan, operasi, modal) tidak ikut terhapus: product_id-nya
 * menjadi null (FK nullOnDelete) dan snapshot kode/nama/harga/qty yang
 * sudah tersimpan di baris riwayat tetap tampil. Stok per lokasi barang
 * ikut terhapus (cascade product_stock_locations).
 *
 * Penolakan hanya bila:
 * - masih ada pesanan aktif draft/confirmed yang memuat barang
 *   (pesanan belum final; selesaikan/batalkan dulu), atau
 * - masih ada retur yang menunggu inspeksi (stok pending-nya tidak
 *   akan punya tempat kembali bila barang dihapus).
 */
class ProductDeleteService
{
    /**
     * Tabel riwayat yang snapshot kode/namanya dilengkapi dari barang
     * sebelum dihapus (bila belum terisi).
     *
     * @var list<string>
     */
    private const SNAPSHOT_TABLES = [
        'stock_movements',
        'stock_receipt_items',
        'stock_operations',
        'product_cost_histories',
        'stock_reservations',
        'stock_holds',
        'sales_return_inspection_items',
    ];

    /**
     * @return array{eligible: bool, reasons: list<string>, active_order_numbers: list<string>}
     */
    public function checkEligibility(Product $product): array
    {
        $reasons = [];

        $activeOrders = Order::withoutGlobalScopes()
            ->whereIn('status', [Order::STATUS_DRAFT, Order::STATUS_CONFIRMED])
            ->whereHas('items', fn ($q) => $q->where('product_id', $product->id))
            ->orderBy('id')
            ->pluck('order_number')
            ->all();

        if ($activeOrders !== []) {
            $reasons[] = 'has_active_orders';
        }

        $pendingReturnPieces = (int) DB::table('sales_return_items')
            ->where('product_id', $product->id)
            ->selectRaw('COALESCE(SUM(returned_pieces - inspected_pieces), 0) as pending')
            ->value('pending');

        if ($pendingReturnPieces > 0 || (int) ($product->return_pending_inspection_stock ?? 0) > 0) {
            $reasons[] = 'has_pending_return_inspection';
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'active_order_numbers' => $activeOrders,
        ];
    }

    /**
     * Atomically hard-delete an active/inactive (non-trashed) product.
     *
     * @return array<string, mixed>
     */
    public function hardDelete(
        int $productId,
        int $expectedVersion,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($productId, $expectedVersion, $actor, $ipAddress, $userAgent): array {
            $product = Product::query()->lockForUpdate()->find($productId);

            if ($product === null) {
                return ['not_found' => true];
            }

            if ((int) $product->version !== $expectedVersion) {
                return [
                    'conflict' => true,
                    'product' => $product,
                ];
            }

            return $this->executeHardDeleteLocked(
                product: $product,
                actorId: $actor->id,
                action: 'product.deleted',
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );
        });
    }

    /**
     * Atomically hard-delete an existing soft-deleted product.
     *
     * @return array<string, mixed>
     */
    public function purgeSoftDeleted(int $productId): array
    {
        return DB::transaction(function () use ($productId): array {
            $product = Product::onlyTrashed()->lockForUpdate()->find($productId);

            if ($product === null) {
                return ['not_found' => true];
            }

            return $this->executeHardDeleteLocked(
                product: $product,
                actorId: null,
                action: 'product.purged_soft_deleted',
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function executeHardDeleteLocked(
        Product $product,
        ?int $actorId,
        string $action,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $eligibility = $this->checkEligibility($product);

        if (! $eligibility['eligible']) {
            return [
                'blocked' => true,
                'reasons' => $eligibility['reasons'],
                'active_order_numbers' => $eligibility['active_order_numbers'],
                'message' => $this->blockedMessage($eligibility),
            ];
        }

        $deletedId = (int) $product->id;
        $itemCode = (string) $product->item_code;
        $before = [
            'id' => $deletedId,
            'item_code' => $itemCode,
            'name' => $product->name,
            'is_active' => (bool) $product->is_active,
            'sellable_stock' => (int) $product->sellable_stock,
            'reserved_stock' => (int) $product->reserved_stock,
            'unsellable_stock' => (int) $product->unsellable_stock,
            'latest_cost_piece' => $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null,
            'stock_locations' => $product->stockLocationsPayload(),
        ];

        // Lengkapi snapshot riwayat yang belum punya kode/nama agar
        // tetap terbaca setelah product_id-nya menjadi null.
        foreach (self::SNAPSHOT_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'item_code_snapshot')) {
                continue;
            }
            DB::table($table)
                ->where('product_id', $deletedId)
                ->whereNull('item_code_snapshot')
                ->update([
                    'item_code_snapshot' => $itemCode,
                    'product_name_snapshot' => $product->name,
                ]);
        }

        $historyCounts = [
            'order_items' => OrderItem::withoutGlobalScopes()->where('product_id', $deletedId)->count(),
            'sale_items' => DB::table('sale_items')->where('product_id', $deletedId)->count(),
            'sales_return_items' => DB::table('sales_return_items')->where('product_id', $deletedId)->count(),
            'stock_movements' => DB::table('stock_movements')->where('product_id', $deletedId)->count(),
        ];

        // forceDelete: product_stock_locations cascade terhapus,
        // product_id riwayat menjadi null (snapshot tetap), alokasi
        // lokasi tetap tercatat dengan snapshot-nya.
        $product->forceDelete();

        AuditLog::query()->create([
            'store_id' => $product->store_id,
            'actor_id' => $actorId,
            'target_type' => 'product',
            'entity_id' => $deletedId,
            'action' => $action,
            'changes' => [
                'before' => $before,
                'hard_deleted' => true,
                'history_preserved_as_snapshot' => $historyCounts,
            ],
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);

        return [
            'deleted' => true,
            'product_id' => $deletedId,
            'item_code' => $itemCode,
            'history_preserved_as_snapshot' => $historyCounts,
        ];
    }

    /**
     * @param  array{reasons: list<string>, active_order_numbers: list<string>}  $eligibility
     */
    private function blockedMessage(array $eligibility): string
    {
        if (in_array('has_active_orders', $eligibility['reasons'], true)) {
            $numbers = implode(', ', array_slice($eligibility['active_order_numbers'], 0, 5));
            $more = count($eligibility['active_order_numbers']) > 5
                ? ' dan '.(count($eligibility['active_order_numbers']) - 5).' pesanan lain'
                : '';

            return "Barang tidak bisa dihapus permanen karena masih ada pesanan aktif (draft/confirmed) yang memuat barang ini: {$numbers}{$more}. Selesaikan finalisasi atau batalkan pesanan tersebut dulu.";
        }

        return 'Barang tidak bisa dihapus permanen karena masih ada retur yang menunggu inspeksi. Selesaikan inspeksi retur dulu.';
    }
}

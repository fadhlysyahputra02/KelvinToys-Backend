<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReservation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditInventoryInvariants extends Command
{
    protected $signature = 'app:audit-inventory-invariants';

    protected $description = 'Audit read-only terhadap invarian saldo stok, ledger, booking, retur, dan refund (tanpa auto-repair).';

    public function handle(): int
    {
        $issues = [];

        // 1. Product bucket balances vs StockMovement ledger sums
        $ledgerSums = DB::table('stock_movements')
            ->select('product_id', 'stock_bucket')
            ->selectRaw('COALESCE(SUM(quantity_delta), 0) as total_delta')
            ->groupBy('product_id', 'stock_bucket')
            ->get()
            ->groupBy('product_id');

        $activeReservations = DB::table('stock_reservations')
            ->where('status', StockReservation::STATUS_ACTIVE)
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(reserved_pieces), 0) as total_reserved')
            ->groupBy('product_id')
            ->pluck('total_reserved', 'product_id');

        Product::withTrashed()->orderBy('id')->chunk(200, function ($products) use (&$issues, $ledgerSums, $activeReservations): void {
            foreach ($products as $product) {
                $rows = collect($ledgerSums->get($product->id, []))->keyBy('stock_bucket');

                $sellableLedger = (int) ($rows->get(StockMovement::BUCKET_SELLABLE)->total_delta ?? 0);
                $unsellableLedger = (int) ($rows->get(StockMovement::BUCKET_UNSELLABLE)->total_delta ?? 0);
                $pendingLedger = (int) ($rows->get(StockMovement::BUCKET_RETURN_PENDING_INSPECTION)->total_delta ?? 0);

                if ((int) $product->sellable_stock !== $sellableLedger) {
                    $issues[] = "Product #{$product->id}: sellable_stock ({$product->sellable_stock}) != ledger ({$sellableLedger})";
                }
                if ((int) $product->unsellable_stock !== $unsellableLedger) {
                    $issues[] = "Product #{$product->id}: unsellable_stock ({$product->unsellable_stock}) != ledger ({$unsellableLedger})";
                }
                if ((int) ($product->return_pending_inspection_stock ?? 0) !== $pendingLedger) {
                    $issues[] = "Product #{$product->id}: return_pending_inspection_stock ({$product->return_pending_inspection_stock}) != ledger ({$pendingLedger})";
                }

                $expectedReserved = (int) ($activeReservations[$product->id] ?? 0);
                if ((int) $product->reserved_stock !== $expectedReserved) {
                    $issues[] = "Product #{$product->id}: reserved_stock ({$product->reserved_stock}) != active_reservations ({$expectedReserved})";
                }

                $locationSums = DB::table('product_stock_locations')
                    ->where('product_id', $product->id)
                    ->selectRaw('COALESCE(SUM(quantity_pieces), 0) as qty, COALESCE(SUM(reserved_pieces), 0) as reserved')
                    ->first();
                if ($locationSums !== null
                    && ((int) $locationSums->qty !== (int) $product->sellable_stock
                        || (int) $locationSums->reserved !== (int) $product->reserved_stock)) {
                    $issues[] = "Product #{$product->id}: total lokasi (qty {$locationSums->qty}, reserved {$locationSums->reserved}) != agregat (sellable {$product->sellable_stock}, reserved {$product->reserved_stock})";
                }

                if ($product->availableStock() < 0) {
                    $issues[] = "Product #{$product->id}: available_stock negatif ({$product->availableStock()})";
                }
            }
        });

        // 2. Returned qty vs sold qty per sale_item
        $overReturned = DB::table('sale_items')
            ->join('sales_return_items', 'sales_return_items.sale_item_id', '=', 'sale_items.id')
            ->select('sale_items.id', 'sale_items.total_pieces')
            ->selectRaw('SUM(sales_return_items.returned_pieces) as total_returned')
            ->groupBy('sale_items.id', 'sale_items.total_pieces')
            ->havingRaw('SUM(sales_return_items.returned_pieces) > sale_items.total_pieces')
            ->get();

        foreach ($overReturned as $row) {
            $issues[] = "SaleItem #{$row->id}: total_returned ({$row->total_returned}) > total_pieces ({$row->total_pieces})";
        }

        // 3. Inspected qty > returned qty
        $overInspected = DB::table('sales_return_items')
            ->whereColumn('inspected_pieces', '>', 'returned_pieces')
            ->pluck('id');

        foreach ($overInspected as $id) {
            $issues[] = "SalesReturnItem #{$id}: inspected_pieces > returned_pieces";
        }

        // 4. Refund paid > refund due
        $overRefunded = DB::table('sales_returns')
            ->whereColumn('refund_paid', '>', 'refund_due')
            ->pluck('id');

        foreach ($overRefunded as $id) {
            $issues[] = "SalesReturn #{$id}: refund_paid > refund_due";
        }

        if ($issues === []) {
            $this->info('Audit invarian OK: seluruh saldo, ledger, booking, retur, dan refund konsisten.');

            return self::SUCCESS;
        }

        $this->error('Ditemukan '.count($issues).' ketidakkonsistenan:');
        foreach ($issues as $issue) {
            $this->line(' - '.$issue);
        }

        return self::FAILURE;
    }
}

<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\StockHold;
use App\Models\WarehouseChecklist;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan dashboard admin toko yang sedang login.
 *
 * Definisi angka penjualan/laba/pcs mengikuti ReportService persis
 * (net_sales = gross - diskon - retur terposting pada periode sama,
 * gross_profit = net_sales - (COGS - reversal retur), pcs_sold =
 * pcs terjual final sebelum dikurangi pcs retur, sama seperti
 * profit_summary laporan). Produk terlaris diurutkan dari pcs bersih
 * (terjual - retur, net_pcs laporan per produk).
 */
class DashboardService
{
    public const LOW_STOCK_THRESHOLD = 12;

    public function __construct(
        private readonly ReportService $reports,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function adminDashboard(): array
    {
        $tz = $this->reports->businessTimezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $dateTo = $today->format('Y-m-d');
        $dateFrom = $today->subDays(6)->format('Y-m-d');

        $todaySummary = $this->reports->summary($dateTo, $dateTo)['profit_summary'];
        $weekSummary = $this->reports->summary($dateFrom, $dateTo)['profit_summary'];
        $trendItems = collect($this->reports->trends($dateFrom, $dateTo, 'day')['items'])
            ->keyBy('period');

        $daily = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = $today->subDays($i)->format('Y-m-d');
            $row = $trendItems->get($date);
            $daily[] = [
                'date' => $date,
                'net_sales' => $row['net_sales'] ?? '0.00',
                'gross_profit' => $row['gross_profit'] ?? '0.00',
                'transactions' => (int) ($row['sale_count'] ?? 0),
                'recent_sales' => $this->recentSalesForDate($date),
            ];
        }

        return [
            'today' => [
                'date' => $dateTo,
                'net_sales' => $todaySummary['net_sales'],
                'gross_profit' => $todaySummary['gross_profit'],
                'transactions' => (int) $todaySummary['sale_count'],
                'pcs_sold' => (int) $todaySummary['pcs_sold'],
            ],
            'last_7_days' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'net_sales' => $weekSummary['net_sales'],
                'gross_profit' => $weekSummary['gross_profit'],
                'transactions' => (int) $weekSummary['sale_count'],
                'pcs_sold' => (int) $weekSummary['pcs_sold'],
                'daily' => $daily,
            ],
            'low_stock' => $this->lowStock(),
            'pending' => $this->pending(),
            'top_products' => $this->topProducts($dateFrom, $dateTo),
            'recent_sales' => $this->recentSales(),
        ];
    }

    /**
     * Produk aktif dengan stok tersedia (layak jual - reservasi pesanan
     * terkonfirmasi - hold sementara aktif) di bawah ambang, sama seperti
     * available_stock di daftar inventaris.
     *
     * @return array{threshold: int, count: int, items: list<array<string, mixed>>}
     */
    private function lowStock(): array
    {
        $holds = DB::table('stock_holds')
            ->select('product_id')
            ->selectRaw('SUM(held_pieces) as held_pieces')
            ->where('status', StockHold::STATUS_ACTIVE)
            ->where('expires_at', '>', now())
            ->groupBy('product_id');

        $availableExpr = 'products.sellable_stock - products.reserved_stock - COALESCE(active_holds.held_pieces, 0)';

        $base = Product::query()
            ->leftJoinSub($holds, 'active_holds', 'active_holds.product_id', '=', 'products.id')
            ->where('products.is_active', true)
            ->whereRaw("({$availableExpr}) < ?", [self::LOW_STOCK_THRESHOLD]);

        $count = (clone $base)->count('products.id');

        $items = $base
            ->select('products.id', 'products.item_code', 'products.name', 'products.sellable_stock')
            ->selectRaw("({$availableExpr}) as available_stock_value")
            ->orderByRaw($availableExpr)
            ->orderBy('products.name')
            ->limit(10)
            ->get()
            ->map(fn (Product $product): array => [
                'id' => (int) $product->id,
                'item_code' => $product->item_code,
                'name' => $product->name,
                'sellable_stock' => (int) $product->sellable_stock,
                'available_stock' => (int) $product->available_stock_value,
            ])
            ->all();

        return [
            'threshold' => self::LOW_STOCK_THRESHOLD,
            'count' => $count,
            'items' => $items,
        ];
    }

    /**
     * @return array{orders_confirmed: int, returns_pending_inspection: int, warehouse_checklists_unfinished: int}
     */
    private function pending(): array
    {
        return [
            'orders_confirmed' => Order::query()
                ->where('status', Order::STATUS_CONFIRMED)
                ->count(),
            // Inspeksi belum selesai: belum mulai (pending) atau baru
            // sebagian (partial), sama-sama masih menunggu ditindaklanjuti.
            'returns_pending_inspection' => SalesReturn::query()
                ->whereIn('inspection_status', [
                    SalesReturn::INSPECTION_PENDING,
                    SalesReturn::INSPECTION_PARTIAL,
                ])
                ->count(),
            // Sama seperti daftar checklist gudang status pending:
            // pesanan confirmed/finalized yang checklistnya belum
            // completed, termasuk yang checklistnya belum dibuat.
            // Checklist per lokasi: pesanan belum selesai bila belum
            // ada checklist sama sekali atau ada lokasi yang
            // checklistnya belum completed.
            'warehouse_checklists_unfinished' => Order::query()
                ->whereIn('status', WarehouseChecklistService::ELIGIBLE_ORDER_STATUSES)
                ->where(function (Builder $query): void {
                    $query->whereDoesntHave('warehouseChecklists')
                        ->orWhereHas('warehouseChecklists', function (Builder $q): void {
                            $q->where('status', '!=', WarehouseChecklist::STATUS_COMPLETED);
                        });
                })
                ->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topProducts(string $dateFrom, string $dateTo): array
    {
        $items = $this->reports->byProduct(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            salesId: null,
            perPage: 5,
            page: 1,
            sortBy: 'net_pcs',
            sortDir: 'desc',
        )['items'];

        return collect($items)
            ->map(fn (array $row): array => [
                'product_id' => (int) $row['product_id'],
                'item_code' => $row['item_code'],
                'name' => $row['product_name'],
                // Pcs bersih setelah retur (net_pcs laporan per produk).
                'pcs_sold' => (int) $row['net_pcs'],
                'net_sales' => $row['net_sales'],
            ])
            ->all();
    }

    /**
     * Sepuluh transaksi final terakhir pada satu tanggal bisnis,
     * untuk detail saat batang grafik hari itu diklik.
     *
     * @return list<array<string, mixed>>
     */
    private function recentSalesForDate(string $date): array
    {
        $period = $this->reports->resolvePeriod($date, $date);

        return Sale::query()
            ->with(['salesOwner:id,name', 'order:id,order_number,status'])
            ->where('finalized_at', '>=', $period['start_utc'])
            ->where('finalized_at', '<', $period['end_exclusive_utc'])
            ->orderByDesc('finalized_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (Sale $sale): array => $this->saleSummary($sale))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentSales(): array
    {
        return Sale::query()
            ->with(['salesOwner:id,name', 'order:id,order_number,status'])
            ->orderByDesc('finalized_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (Sale $sale): array => $this->saleSummary($sale))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function saleSummary(Sale $sale): array
    {
        return [
            'id' => (int) $sale->id,
            'invoice_number' => $sale->sale_number,
            'order_number' => $sale->order?->order_number,
            'status' => $sale->order?->status,
            'finalized_at' => $sale->finalized_at?->toIso8601String(),
            'customer_name' => $sale->customer_name_snapshot !== ''
                ? $sale->customer_name_snapshot
                : null,
            'sales_name' => $sale->salesOwner?->name
                ?? ($sale->sales_owner_name_snapshot !== '' && $sale->sales_owner_name_snapshot !== null
                    ? $sale->sales_owner_name_snapshot
                    : null),
            'net_total' => (string) $sale->net_total,
        ];
    }
}

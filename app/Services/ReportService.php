<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function businessTimezone(): string
    {
        return (string) config('reports.business_timezone', 'Asia/Jakarta');
    }

    private function currentStoreId(): ?int
    {
        return Product::currentStoreId();
    }

    public function maxRangeDays(): int
    {
        return max(1, (int) config('reports.max_range_days', 366));
    }

    /**
     * @return array{start_utc: string, end_exclusive_utc: string, date_from: string, date_to: string, timezone: string, offset: string}
     */
    public function resolvePeriod(string $dateFrom, string $dateTo): array
    {
        $tz = $this->businessTimezone();
        $appTz = (string) config('app.timezone', 'UTC');

        $startLocal = CarbonImmutable::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay();
        $endExclusiveLocal = CarbonImmutable::createFromFormat('Y-m-d', $dateTo, $tz)->addDay()->startOfDay();

        return [
            'start_utc' => $startLocal->setTimezone($appTz)->format('Y-m-d H:i:s'),
            'end_exclusive_utc' => $endExclusiveLocal->setTimezone($appTz)->format('Y-m-d H:i:s'),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'timezone' => $tz,
            'offset' => $startLocal->format('P'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $dateFrom, string $dateTo, ?int $salesId = null): array
    {
        $period = $this->resolvePeriod($dateFrom, $dateTo);
        $asOf = CarbonImmutable::now($period['timezone']);

        return $this->readConsistent(function () use ($period, $salesId, $asOf): array {
            $salesAgg = DB::table('sales')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales.store_id', $this->currentStoreId()))
                ->where('finalized_at', '>=', $period['start_utc'])
                ->where('finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->selectRaw('COUNT(*) as sale_count')
                ->selectRaw('COALESCE(SUM(gross_total), 0) as gross_sales_before_discount')
                ->selectRaw('COALESCE(SUM(discount_total), 0) as sales_discount')
                ->selectRaw('COALESCE(SUM(net_total), 0) as sales_after_discount')
                ->selectRaw('COALESCE(SUM(cost_total), 0) as sales_cogs')
                ->selectRaw('COALESCE(SUM(cash_applied), 0) as cash_received_applied')
                ->selectRaw('COALESCE(SUM(transfer_amount), 0) as transfer_received')
                ->first();

            $pcsSoldRow = DB::table('sale_items')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sale_items.store_id', $this->currentStoreId()))
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.finalized_at', '>=', $period['start_utc'])
                ->where('sales.finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales.sales_owner_id', $salesId))
                ->selectRaw('COALESCE(SUM(sale_items.total_pieces), 0) as pcs_sold')
                ->first();

            $returnsAgg = DB::table('sales_returns')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_returns.store_id', $this->currentStoreId()))
                ->where('posted_at', '>=', $period['start_utc'])
                ->where('posted_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->selectRaw('COUNT(*) as return_document_count')
                ->selectRaw('COALESCE(SUM(refund_due), 0) as posted_return_value')
                ->selectRaw('COALESCE(SUM(cost_reversal_total), 0) as return_cogs_reversal')
                ->selectRaw('COALESCE(SUM(total_returned_pieces), 0) as pcs_returned')
                ->first();

            $refundsAgg = DB::table('sales_return_refunds')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_return_refunds.store_id', $this->currentStoreId()))
                ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_refunds.sales_return_id')
                ->where('sales_return_refunds.settled_at', '>=', $period['start_utc'])
                ->where('sales_return_refunds.settled_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_returns.sales_owner_id', $salesId))
                ->selectRaw('COUNT(*) as refund_settlement_count')
                ->selectRaw('COALESCE(SUM(sales_return_refunds.cash_amount), 0) as cash_refunded')
                ->selectRaw('COALESCE(SUM(sales_return_refunds.transfer_amount), 0) as transfer_refunded')
                ->first();

            $pendingRefundsAgg = DB::table('sales_returns')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_returns.store_id', $this->currentStoreId()))
                ->where('refund_status', SalesReturn::REFUND_PENDING)
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->selectRaw('COUNT(*) as pending_count')
                ->selectRaw('COALESCE(SUM(refund_due - refund_paid), 0) as pending_amount')
                ->first();

            $metrics = $this->computeProfitMetrics(
                grossSalesCents: $this->toCents((string) ($salesAgg->gross_sales_before_discount ?? '0')),
                salesDiscountCents: $this->toCents((string) ($salesAgg->sales_discount ?? '0')),
                postedReturnCents: $this->toCents((string) ($returnsAgg->posted_return_value ?? '0')),
                salesCogsCents: $this->toCents((string) ($salesAgg->sales_cogs ?? '0')),
                returnCogsReversalCents: $this->toCents((string) ($returnsAgg->return_cogs_reversal ?? '0')),
                saleCount: (int) ($salesAgg->sale_count ?? 0),
                returnCount: (int) ($returnsAgg->return_document_count ?? 0),
                pcsSold: (int) ($pcsSoldRow->pcs_sold ?? 0),
                pcsReturned: (int) ($returnsAgg->pcs_returned ?? 0),
            );

            $cashReceivedCents = $this->toCents((string) ($salesAgg->cash_received_applied ?? '0'));
            $transferReceivedCents = $this->toCents((string) ($salesAgg->transfer_received ?? '0'));
            $cashRefundedCents = $this->toCents((string) ($refundsAgg->cash_refunded ?? '0'));
            $transferRefundedCents = $this->toCents((string) ($refundsAgg->transfer_refunded ?? '0'));

            return [
                'metadata' => $this->buildMetadata($period, $salesId),
                'profit_summary' => $metrics,
                'payment_and_refund_movements' => [
                    'cash_received_applied' => $this->fromCents($cashReceivedCents),
                    'transfer_received' => $this->fromCents($transferReceivedCents),
                    'cash_refunded' => $this->fromCents($cashRefundedCents),
                    'transfer_refunded' => $this->fromCents($transferRefundedCents),
                    'net_cash_movement' => $this->fromCents($cashReceivedCents - $cashRefundedCents),
                    'net_transfer_movement' => $this->fromCents($transferReceivedCents - $transferRefundedCents),
                    'refund_settlement_count' => (int) ($refundsAgg->refund_settlement_count ?? 0),
                    'movement_scope_note' => 'Pergerakan bersih dari penerimaan penjualan final dan settlement refund saja; tidak mencakup saldo awal maupun pengeluaran kas/bank lain.',
                ],
                'current_pending_refunds' => [
                    'label' => 'Refund tertunda saat ini',
                    'as_of' => $asOf->toIso8601String(),
                    'pending_return_count' => (int) ($pendingRefundsAgg->pending_count ?? 0),
                    'pending_refund_amount' => $this->fromCents($this->toCents((string) ($pendingRefundsAgg->pending_amount ?? '0'))),
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function trends(string $dateFrom, string $dateTo, string $grouping, ?int $salesId = null): array
    {
        $period = $this->resolvePeriod($dateFrom, $dateTo);

        return $this->readConsistent(function () use ($period, $grouping, $salesId): array {
            $salesExpr = $this->bucketSqlExpression('sales.finalized_at', $grouping, $period['offset']);
            $returnExpr = $this->bucketSqlExpression('sales_returns.posted_at', $grouping, $period['offset']);
            $refundExpr = $this->bucketSqlExpression('sales_return_refunds.settled_at', $grouping, $period['offset']);

            $salesRows = DB::table('sales')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales.store_id', $this->currentStoreId()))
                ->where('finalized_at', '>=', $period['start_utc'])
                ->where('finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->selectRaw("{$salesExpr} as period_key")
                ->selectRaw('COUNT(*) as sale_count')
                ->selectRaw('COALESCE(SUM(gross_total), 0) as gross_sales')
                ->selectRaw('COALESCE(SUM(discount_total), 0) as sales_discount')
                ->selectRaw('COALESCE(SUM(cost_total), 0) as sales_cogs')
                ->selectRaw('COALESCE(SUM(cash_applied), 0) as cash_received_applied')
                ->selectRaw('COALESCE(SUM(transfer_amount), 0) as transfer_received')
                ->groupBy('period_key')
                ->get()
                ->keyBy('period_key');

            $pcsSoldRows = DB::table('sale_items')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sale_items.store_id', $this->currentStoreId()))
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.finalized_at', '>=', $period['start_utc'])
                ->where('sales.finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales.sales_owner_id', $salesId))
                ->selectRaw("{$salesExpr} as period_key")
                ->selectRaw('COALESCE(SUM(sale_items.total_pieces), 0) as pcs_sold')
                ->groupBy('period_key')
                ->get()
                ->keyBy('period_key');

            $returnRows = DB::table('sales_returns')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_returns.store_id', $this->currentStoreId()))
                ->where('posted_at', '>=', $period['start_utc'])
                ->where('posted_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->selectRaw("{$returnExpr} as period_key")
                ->selectRaw('COUNT(*) as return_document_count')
                ->selectRaw('COALESCE(SUM(refund_due), 0) as posted_return_value')
                ->selectRaw('COALESCE(SUM(cost_reversal_total), 0) as return_cogs_reversal')
                ->selectRaw('COALESCE(SUM(total_returned_pieces), 0) as pcs_returned')
                ->groupBy('period_key')
                ->get()
                ->keyBy('period_key');

            $refundRows = DB::table('sales_return_refunds')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_return_refunds.store_id', $this->currentStoreId()))
                ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_refunds.sales_return_id')
                ->where('sales_return_refunds.settled_at', '>=', $period['start_utc'])
                ->where('sales_return_refunds.settled_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_returns.sales_owner_id', $salesId))
                ->selectRaw("{$refundExpr} as period_key")
                ->selectRaw('COALESCE(SUM(sales_return_refunds.cash_amount), 0) as cash_refunded')
                ->selectRaw('COALESCE(SUM(sales_return_refunds.transfer_amount), 0) as transfer_refunded')
                ->groupBy('period_key')
                ->get()
                ->keyBy('period_key');

            $keys = collect()
                ->merge($salesRows->keys())
                ->merge($returnRows->keys())
                ->merge($refundRows->keys())
                ->unique()
                ->sort()
                ->values();

            $items = $keys->map(function (string $key) use ($salesRows, $pcsSoldRows, $returnRows, $refundRows): array {
                $s = $salesRows->get($key);
                $ps = $pcsSoldRows->get($key);
                $r = $returnRows->get($key);
                $rf = $refundRows->get($key);

                $metrics = $this->computeProfitMetrics(
                    grossSalesCents: $this->toCents((string) ($s->gross_sales ?? '0')),
                    salesDiscountCents: $this->toCents((string) ($s->sales_discount ?? '0')),
                    postedReturnCents: $this->toCents((string) ($r->posted_return_value ?? '0')),
                    salesCogsCents: $this->toCents((string) ($s->sales_cogs ?? '0')),
                    returnCogsReversalCents: $this->toCents((string) ($r->return_cogs_reversal ?? '0')),
                    saleCount: (int) ($s->sale_count ?? 0),
                    returnCount: (int) ($r->return_document_count ?? 0),
                    pcsSold: (int) ($ps->pcs_sold ?? 0),
                    pcsReturned: (int) ($r->pcs_returned ?? 0),
                );

                $cashIn = $this->toCents((string) ($s->cash_received_applied ?? '0'));
                $transferIn = $this->toCents((string) ($s->transfer_received ?? '0'));
                $cashOut = $this->toCents((string) ($rf->cash_refunded ?? '0'));
                $transferOut = $this->toCents((string) ($rf->transfer_refunded ?? '0'));

                return array_merge(['period' => $key], $metrics, [
                    'cash_received_applied' => $this->fromCents($cashIn),
                    'transfer_received' => $this->fromCents($transferIn),
                    'cash_refunded' => $this->fromCents($cashOut),
                    'transfer_refunded' => $this->fromCents($transferOut),
                    'net_cash_movement' => $this->fromCents($cashIn - $cashOut),
                    'net_transfer_movement' => $this->fromCents($transferIn - $transferOut),
                ]);
            })->all();

            return [
                'metadata' => array_merge($this->buildMetadata($period, $salesId), ['grouping' => $grouping]),
                'items' => $items,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function bySales(string $dateFrom, string $dateTo, ?int $salesId = null): array
    {
        $period = $this->resolvePeriod($dateFrom, $dateTo);

        return $this->readConsistent(function () use ($period, $salesId): array {
            $salesRows = DB::table('sales')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales.store_id', $this->currentStoreId()))
                ->where('finalized_at', '>=', $period['start_utc'])
                ->where('finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->select('sales_owner_id')
                ->selectRaw('COUNT(*) as sale_count')
                ->selectRaw('COALESCE(SUM(gross_total), 0) as gross_sales')
                ->selectRaw('COALESCE(SUM(discount_total), 0) as sales_discount')
                ->selectRaw('COALESCE(SUM(cost_total), 0) as sales_cogs')
                ->selectRaw('COALESCE(SUM(cash_applied), 0) as cash_received_applied')
                ->selectRaw('COALESCE(SUM(transfer_amount), 0) as transfer_received')
                ->selectRaw('MAX(sales_owner_name_snapshot) as fallback_name')
                ->groupBy('sales_owner_id')
                ->get()
                ->keyBy('sales_owner_id');

            $pcsSoldRows = DB::table('sale_items')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sale_items.store_id', $this->currentStoreId()))
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.finalized_at', '>=', $period['start_utc'])
                ->where('sales.finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales.sales_owner_id', $salesId))
                ->select('sales.sales_owner_id')
                ->selectRaw('COALESCE(SUM(sale_items.total_pieces), 0) as pcs_sold')
                ->groupBy('sales.sales_owner_id')
                ->get()
                ->keyBy('sales_owner_id');

            $returnRows = DB::table('sales_returns')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_returns.store_id', $this->currentStoreId()))
                ->where('posted_at', '>=', $period['start_utc'])
                ->where('posted_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId))
                ->select('sales_owner_id')
                ->selectRaw('COUNT(*) as return_document_count')
                ->selectRaw('COALESCE(SUM(refund_due), 0) as posted_return_value')
                ->selectRaw('COALESCE(SUM(cost_reversal_total), 0) as return_cogs_reversal')
                ->selectRaw('COALESCE(SUM(total_returned_pieces), 0) as pcs_returned')
                ->selectRaw('MAX(sales_owner_name_snapshot) as fallback_name')
                ->groupBy('sales_owner_id')
                ->get()
                ->keyBy('sales_owner_id');

            $refundRows = DB::table('sales_return_refunds')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_return_refunds.store_id', $this->currentStoreId()))
                ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_refunds.sales_return_id')
                ->where('sales_return_refunds.settled_at', '>=', $period['start_utc'])
                ->where('sales_return_refunds.settled_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_returns.sales_owner_id', $salesId))
                ->select('sales_returns.sales_owner_id')
                ->selectRaw('COALESCE(SUM(sales_return_refunds.cash_amount), 0) as cash_refunded')
                ->selectRaw('COALESCE(SUM(sales_return_refunds.transfer_amount), 0) as transfer_refunded')
                ->groupBy('sales_returns.sales_owner_id')
                ->get()
                ->keyBy('sales_owner_id');

            $ownerIds = collect()
                ->merge($salesRows->keys())
                ->merge($returnRows->keys())
                ->merge($refundRows->keys())
                ->unique()
                ->map(fn ($id): int => (int) $id)
                ->sort()
                ->values();

            $users = User::query()
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('store_id', $this->currentStoreId()))
                ->whereIn('id', $ownerIds->all())
                ->get()
                ->keyBy('id');

            $items = $ownerIds->map(function (int $ownerId) use ($salesRows, $pcsSoldRows, $returnRows, $refundRows, $users): array {
                $s = $salesRows->get($ownerId);
                $ps = $pcsSoldRows->get($ownerId);
                $r = $returnRows->get($ownerId);
                $rf = $refundRows->get($ownerId);
                $user = $users->get($ownerId);

                $metrics = $this->computeProfitMetrics(
                    grossSalesCents: $this->toCents((string) ($s->gross_sales ?? '0')),
                    salesDiscountCents: $this->toCents((string) ($s->sales_discount ?? '0')),
                    postedReturnCents: $this->toCents((string) ($r->posted_return_value ?? '0')),
                    salesCogsCents: $this->toCents((string) ($s->sales_cogs ?? '0')),
                    returnCogsReversalCents: $this->toCents((string) ($r->return_cogs_reversal ?? '0')),
                    saleCount: (int) ($s->sale_count ?? 0),
                    returnCount: (int) ($r->return_document_count ?? 0),
                    pcsSold: (int) ($ps->pcs_sold ?? 0),
                    pcsReturned: (int) ($r->pcs_returned ?? 0),
                );

                $cashIn = $this->toCents((string) ($s->cash_received_applied ?? '0'));
                $transferIn = $this->toCents((string) ($s->transfer_received ?? '0'));
                $cashOut = $this->toCents((string) ($rf->cash_refunded ?? '0'));
                $transferOut = $this->toCents((string) ($rf->transfer_refunded ?? '0'));

                return array_merge([
                    'sales_id' => $ownerId,
                    'sales_name' => $user?->name ?? ($s->fallback_name ?? ($r->fallback_name ?? null)),
                    'username' => $user?->username,
                    'is_active' => $user !== null ? (bool) $user->is_active : null,
                ], $metrics, [
                    'cash_received_applied' => $this->fromCents($cashIn),
                    'transfer_received' => $this->fromCents($transferIn),
                    'cash_refunded' => $this->fromCents($cashOut),
                    'transfer_refunded' => $this->fromCents($transferOut),
                    'net_cash_movement' => $this->fromCents($cashIn - $cashOut),
                    'net_transfer_movement' => $this->fromCents($transferIn - $transferOut),
                ]);
            })->all();

            return [
                'metadata' => array_merge($this->buildMetadata($period, $salesId), [
                    'sales_label_rule' => 'Grouped by sales_owner_id; label uses current user record name with snapshot fallback.',
                ]),
                'items' => $items,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function byProduct(
        string $dateFrom,
        string $dateTo,
        ?int $salesId,
        int $perPage,
        int $page,
        string $sortBy,
        string $sortDir,
    ): array {
        $period = $this->resolvePeriod($dateFrom, $dateTo);

        return $this->readConsistent(function () use ($period, $salesId, $perPage, $page, $sortBy, $sortDir): array {
            $saleItemRows = DB::table('sale_items')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sale_items.store_id', $this->currentStoreId()))
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.finalized_at', '>=', $period['start_utc'])
                ->where('sales.finalized_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales.sales_owner_id', $salesId))
                ->select('sale_items.product_id')
                ->selectRaw('COALESCE(SUM(sale_items.total_pieces), 0) as pcs_sold')
                ->selectRaw('COALESCE(SUM(sale_items.gross_line_amount), 0) as gross_sales')
                ->selectRaw('COALESCE(SUM(sale_items.discount_amount), 0) as sales_discount')
                ->selectRaw('COALESCE(SUM(sale_items.line_cost_total), 0) as sales_cogs')
                ->selectRaw('MAX(sale_items.item_code_snapshot) as item_code_snapshot')
                ->selectRaw('MAX(sale_items.product_name_snapshot) as product_name_snapshot')
                ->groupBy('sale_items.product_id')
                ->get()
                ->keyBy('product_id');

            $returnItemRows = DB::table('sales_return_items')
                ->when($this->currentStoreId() !== null, fn ($q) => $q->where('sales_return_items.store_id', $this->currentStoreId()))
                ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
                ->where('sales_returns.posted_at', '>=', $period['start_utc'])
                ->where('sales_returns.posted_at', '<', $period['end_exclusive_utc'])
                ->when($salesId !== null, fn ($q) => $q->where('sales_returns.sales_owner_id', $salesId))
                ->select('sales_return_items.product_id')
                ->selectRaw('COALESCE(SUM(sales_return_items.returned_pieces), 0) as pcs_returned')
                ->selectRaw('COALESCE(SUM(sales_return_items.net_refund_amount), 0) as posted_return_value')
                ->selectRaw('COALESCE(SUM(sales_return_items.cost_reversal_amount), 0) as return_cogs_reversal')
                ->selectRaw('MAX(sales_return_items.item_code_snapshot) as item_code_snapshot')
                ->selectRaw('MAX(sales_return_items.product_name_snapshot) as product_name_snapshot')
                ->groupBy('sales_return_items.product_id')
                ->get()
                ->keyBy('product_id');

            $productIds = collect()
                ->merge($saleItemRows->keys())
                ->merge($returnItemRows->keys())
                ->unique()
                ->map(fn ($id): int => (int) $id)
                ->values();

            $products = Product::withTrashed()
                ->whereIn('id', $productIds->all())
                ->get()
                ->keyBy('id');

            $merged = $productIds->map(function (int $productId) use ($saleItemRows, $returnItemRows, $products): array {
                $s = $saleItemRows->get($productId);
                $r = $returnItemRows->get($productId);
                /** @var Product|null $product */
                $product = $products->get($productId);

                $grossSalesCents = $this->toCents((string) ($s->gross_sales ?? '0'));
                $discountCents = $this->toCents((string) ($s->sales_discount ?? '0'));
                $returnCents = $this->toCents((string) ($r->posted_return_value ?? '0'));
                $salesCogsCents = $this->toCents((string) ($s->sales_cogs ?? '0'));
                $returnCogsCents = $this->toCents((string) ($r->return_cogs_reversal ?? '0'));

                $salesAfterDiscountCents = $grossSalesCents - $discountCents;
                $netSalesCents = $salesAfterDiscountCents - $returnCents;
                $netCogsCents = $salesCogsCents - $returnCogsCents;
                $grossProfitCents = $netSalesCents - $netCogsCents;
                $pcsSold = (int) ($s->pcs_sold ?? 0);
                $pcsReturned = (int) ($r->pcs_returned ?? 0);

                return [
                    'product_id' => $productId,
                    'item_code' => $product?->item_code ?? ($s->item_code_snapshot ?? ($r->item_code_snapshot ?? '')),
                    'product_name' => $product?->name ?? ($s->product_name_snapshot ?? ($r->product_name_snapshot ?? '')),
                    'product_exists' => $product !== null && ! $product->trashed(),
                    'pcs_sold' => $pcsSold,
                    'pcs_returned' => $pcsReturned,
                    'net_pcs' => $pcsSold - $pcsReturned,
                    'gross_sales_before_discount' => $this->fromCents($grossSalesCents),
                    'sales_discount' => $this->fromCents($discountCents),
                    'sales_after_discount' => $this->fromCents($salesAfterDiscountCents),
                    'posted_return_value' => $this->fromCents($returnCents),
                    'net_sales' => $this->fromCents($netSalesCents),
                    'sales_cogs' => $this->fromCents($salesCogsCents),
                    'return_cogs_reversal' => $this->fromCents($returnCogsCents),
                    'net_cogs' => $this->fromCents($netCogsCents),
                    'gross_profit' => $this->fromCents($grossProfitCents),
                    'gross_margin_percent' => $this->computeMarginPercent($grossProfitCents, $netSalesCents),
                    '_sort_net_sales' => $netSalesCents,
                    '_sort_gross_profit' => $grossProfitCents,
                ];
            });

            $sorted = $merged->sort(function (array $a, array $b) use ($sortBy, $sortDir): int {
                $cmp = match ($sortBy) {
                    'gross_profit' => $a['_sort_gross_profit'] <=> $b['_sort_gross_profit'],
                    'pcs_sold' => $a['pcs_sold'] <=> $b['pcs_sold'],
                    'net_pcs' => $a['net_pcs'] <=> $b['net_pcs'],
                    'product_id' => $a['product_id'] <=> $b['product_id'],
                    default => $a['_sort_net_sales'] <=> $b['_sort_net_sales'],
                };

                if ($cmp === 0) {
                    $cmp = $a['product_id'] <=> $b['product_id'];
                }

                return $sortDir === 'asc' ? $cmp : -$cmp;
            })->values();

            $total = $sorted->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $slice = $sorted->forPage($page, $perPage)->values()->map(function (array $row): array {
                unset($row['_sort_net_sales'], $row['_sort_gross_profit']);

                return $row;
            })->all();

            return [
                'metadata' => array_merge($this->buildMetadata($period, $salesId), [
                    'grouping_rule' => 'Grouped strictly by stable product_id; recycled item_codes on different IDs are never merged.',
                ]),
                'items' => $slice,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function salesDetail(
        string $dateFrom,
        string $dateTo,
        ?int $salesId,
        int $perPage,
        string $sortBy,
        string $sortDir,
    ): array {
        $period = $this->resolvePeriod($dateFrom, $dateTo);

        $query = Sale::query()
            ->with(['salesOwner', 'finalizer', 'items'])
            ->where('finalized_at', '>=', $period['start_utc'])
            ->where('finalized_at', '<', $period['end_exclusive_utc'])
            ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId));

        $sortColumn = match ($sortBy) {
            'net_total' => 'net_total',
            'gross_profit' => 'gross_profit',
            default => 'finalized_at',
        };
        $query->orderBy($sortColumn, $sortDir)->orderBy('id', $sortDir);

        $paginator = $query->paginate($perPage);

        return [
            'metadata' => $this->buildMetadata($period, $salesId),
            'items' => collect($paginator->items())->map(
                fn (Sale $sale): array => $sale->toApiArray(includeCost: true, includeItems: true)
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function returnsDetail(
        string $dateFrom,
        string $dateTo,
        ?int $salesId,
        int $perPage,
        string $sortBy,
        string $sortDir,
    ): array {
        $period = $this->resolvePeriod($dateFrom, $dateTo);

        $query = SalesReturn::query()
            ->with(['sale', 'salesOwner', 'creator', 'refund'])
            ->where('posted_at', '>=', $period['start_utc'])
            ->where('posted_at', '<', $period['end_exclusive_utc'])
            ->when($salesId !== null, fn ($q) => $q->where('sales_owner_id', $salesId));

        $sortColumn = match ($sortBy) {
            'refund_due' => 'refund_due',
            default => 'posted_at',
        };
        $query->orderBy($sortColumn, $sortDir)->orderBy('id', $sortDir);

        $paginator = $query->paginate($perPage);

        return [
            'metadata' => $this->buildMetadata($period, $salesId),
            'items' => collect($paginator->items())->map(
                fn (SalesReturn $ret): array => $ret->toApiArray(includeCost: true, includeDetails: false)
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function readConsistent(callable $callback): mixed
    {
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return DB::transaction($callback);
    }

    /**
     * @param  array{start_utc: string, end_exclusive_utc: string, date_from: string, date_to: string, timezone: string, offset: string}  $period
     * @return array<string, mixed>
     */
    private function buildMetadata(array $period, ?int $salesId): array
    {
        return [
            'date_from' => $period['date_from'],
            'date_to' => $period['date_to'],
            'business_timezone' => $period['timezone'],
            'sales_id' => $salesId,
            'generated_at' => CarbonImmutable::now($period['timezone'])->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function computeProfitMetrics(
        int $grossSalesCents,
        int $salesDiscountCents,
        int $postedReturnCents,
        int $salesCogsCents,
        int $returnCogsReversalCents,
        int $saleCount,
        int $returnCount,
        int $pcsSold,
        int $pcsReturned,
    ): array {
        $salesAfterDiscountCents = $grossSalesCents - $salesDiscountCents;
        $netSalesCents = $salesAfterDiscountCents - $postedReturnCents;
        $netCogsCents = $salesCogsCents - $returnCogsReversalCents;
        $grossProfitCents = $netSalesCents - $netCogsCents;

        return [
            'gross_sales_before_discount' => $this->fromCents($grossSalesCents),
            'sales_discount' => $this->fromCents($salesDiscountCents),
            'sales_after_discount' => $this->fromCents($salesAfterDiscountCents),
            'posted_return_value' => $this->fromCents($postedReturnCents),
            'net_sales' => $this->fromCents($netSalesCents),
            'sales_cogs' => $this->fromCents($salesCogsCents),
            'return_cogs_reversal' => $this->fromCents($returnCogsReversalCents),
            'net_cogs' => $this->fromCents($netCogsCents),
            'gross_profit' => $this->fromCents($grossProfitCents),
            'gross_margin_percent' => $this->computeMarginPercent($grossProfitCents, $netSalesCents),
            'sale_count' => $saleCount,
            'return_document_count' => $returnCount,
            'pcs_sold' => $pcsSold,
            'pcs_returned' => $pcsReturned,
        ];
    }

    private function computeMarginPercent(int $grossProfitCents, int $netSalesCents): ?string
    {
        if ($netSalesCents <= 0) {
            return null;
        }

        $negative = $grossProfitCents < 0;
        $absProfit = abs($grossProfitCents);
        // gross_profit / net_sales * 100 in hundredths of a percent (basis points)
        $basisPoints = intdiv((2 * $absProfit * 10000) + $netSalesCents, 2 * $netSalesCents);
        $formatted = $this->fromCents($basisPoints);

        return ($negative && $basisPoints > 0) ? '-'.$formatted : $formatted;
    }

    private function bucketSqlExpression(string $column, string $grouping, string $offset): string
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            $safeOffset = preg_match('/^[+-]\d{2}:\d{2}$/', $offset) ? $offset : '+07:00';
            $format = $grouping === 'month' ? '%Y-%m' : '%Y-%m-%d';

            return "DATE_FORMAT(CONVERT_TZ({$column}, '+00:00', '{$safeOffset}'), '{$format}')";
        }

        // SQLite: convert "+07:00" -> "+7 hours"
        $sign = str_starts_with($offset, '-') ? '-' : '+';
        [$hours, $mins] = array_map('intval', explode(':', ltrim($offset, '+-')));
        $shift = "{$sign}{$hours} hours";
        if ($mins > 0) {
            $shift .= " {$sign}{$mins} minutes";
        }
        $format = $grouping === 'month' ? '%Y-%m' : '%Y-%m-%d';

        return "strftime('{$format}', datetime({$column}, '{$shift}'))";
    }

    private function toCents(string $decimal): int
    {
        $trimmed = trim($decimal);
        $negative = str_starts_with($trimmed, '-');
        if ($negative) {
            $trimmed = substr($trimmed, 1);
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '0');
        $frac = str_pad(substr($frac, 0, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) $frac;

        return $negative ? -$cents : $cents;
    }

    private function fromCents(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $whole = intdiv($abs, 100);
        $frac = $abs % 100;

        return ($negative ? '-' : '').$whole.'.'.str_pad((string) $frac, 2, '0', STR_PAD_LEFT);
    }
}

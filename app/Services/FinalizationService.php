<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\OrderItemStockAllocation;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Support\InventoryBroadcaster;
use App\Support\ProductNameMatcher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FinalizationService
{
    public function __construct(
        private readonly AppNotificationService $notifications,
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * Read-only admin preview for finalizing a confirmed order. Does not modify stock or DB.
     *
     * @param  array<int, array<string, mixed>>  $discountsInput
     * @return array<string, mixed>
     */
    public function preview(int $orderId, array $discountsInput = []): array
    {
        $order = Order::query()->with(['owner', 'items'])->find($orderId);
        if ($order === null) {
            return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
        }

        if ($order->status !== Order::STATUS_CONFIRMED) {
            return $this->error(
                'INVALID_ORDER_STATUS',
                'Hanya pesanan berstatus confirmed yang dapat di-review untuk finalisasi.',
                422,
            );
        }

        $productIds = $order->items->pluck('product_id')->unique()->sort()->values()->all();
        $products = Product::query()->whereIn('id', $productIds)->get()->keyBy('id');

        $discounts = $this->mapDiscounts($order, $discountsInput);
        if (isset($discounts['error'])) {
            return $discounts;
        }

        return [
            'preview' => $this->buildPreviewPayload($order, $products, $discounts['map']),
        ];
    }

    /**
     * Atomically finalize a confirmed order into a Sale with line discounts, cost snapshots, payment, and stock deduction.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function finalize(
        int $orderId,
        string $idempotencyKey,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $expectedVersion = (int) $data['expected_version'];
        $previewFingerprint = (string) $data['preview_fingerprint'];
        $discountsInput = $data['discounts'] ?? [];
        $acknowledgeBelowCost = (bool) ($data['acknowledge_below_cost'] ?? false);
        $transferAmount = ProductNameMatcher::formatDecimal($data['payment']['transfer_amount']);
        $cashTendered = ProductNameMatcher::formatDecimal($data['payment']['cash_tendered']);
        $transferReference = isset($data['payment']['transfer_reference']) && $data['payment']['transfer_reference'] !== null
            ? trim((string) $data['payment']['transfer_reference'])
            : null;
        $notes = isset($data['notes']) && $data['notes'] !== null ? trim((string) $data['notes']) : null;

        $normalizedDiscounts = array_map(static fn (array $d): array => [
            'order_item_id' => (int) $d['order_item_id'],
            'discount_amount' => ProductNameMatcher::formatDecimal($d['discount_amount']),
        ], $discountsInput);
        usort($normalizedDiscounts, static fn (array $a, array $b): int => $a['order_item_id'] <=> $b['order_item_id']);

        $payloadHash = hash('sha256', (string) json_encode([
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
            'preview_fingerprint' => $previewFingerprint,
            'discounts' => $normalizedDiscounts,
            'payment' => [
                'transfer_amount' => $transferAmount,
                'cash_tendered' => $cashTendered,
                'transfer_reference' => $transferReference,
            ],
            'notes' => $notes,
        ]));

        try {
            return DB::transaction(function () use (
                $orderId,
                $idempotencyKey,
                $payloadHash,
                $expectedVersion,
                $previewFingerprint,
                $normalizedDiscounts,
                $acknowledgeBelowCost,
                $transferAmount,
                $cashTendered,
                $transferReference,
                $notes,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_FINALIZE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingFinalizeKey($existingKey, $payloadHash);
                }

                $order = Order::query()
                    ->with(['owner', 'items', 'reservations'])
                    ->lockForUpdate()
                    ->find($orderId);

                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if ($order->status === Order::STATUS_FINALIZED) {
                    return $this->error(
                        'ORDER_ALREADY_FINALIZED',
                        'Pesanan ini sudah difinalisasi sebelumnya.',
                        409,
                    );
                }

                if ($order->status !== Order::STATUS_CONFIRMED) {
                    return $this->error(
                        'INVALID_ORDER_STATUS',
                        'Hanya pesanan berstatus confirmed yang dapat difinalisasi.',
                        422,
                    );
                }

                if ((int) $order->version !== $expectedVersion) {
                    return $this->error(
                        'VERSION_CONFLICT',
                        'Data pesanan telah berubah. Muat ulang preview sebelum finalisasi.',
                        409,
                        [
                            'current_version' => (int) $order->version,
                            'current_order' => $order->toApiArray(includeItems: true),
                        ],
                    );
                }

                $productIds = $order->items->pluck('product_id')->unique()->sort()->values()->all();
                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $discounts = $this->mapDiscounts($order, $normalizedDiscounts);
                if (isset($discounts['error'])) {
                    return $discounts;
                }

                $preview = $this->buildPreviewPayload($order, $products, $discounts['map']);

                if ($preview['preview_fingerprint'] !== $previewFingerprint) {
                    return $this->error(
                        'FINALIZE_PREVIEW_STALE',
                        'Modal atau versi data telah berubah sejak preview. Tinjau ulang preview terbaru sebelum finalisasi.',
                        409,
                        ['latest_preview' => $preview],
                    );
                }

                if ($preview['warnings']['unset_cost_items'] !== []) {
                    return $this->error(
                        'COST_NOT_SET',
                        'Semua barang pada pesanan harus memiliki modal acuan sebelum finalisasi.',
                        422,
                        ['items' => $preview['warnings']['unset_cost_items']],
                    );
                }

                $netTotal = BigDecimal::of($preview['totals']['net_total'])->toScale(2, RoundingMode::HalfUp);
                if ($netTotal->isLessThanOrEqualTo(BigDecimal::zero())) {
                    return $this->error(
                        'ZERO_PAYABLE_NOT_ALLOWED',
                        'Total tagihan bersih harus lebih besar dari nol.',
                        422,
                    );
                }

                if ($preview['warnings']['below_cost_items'] !== [] && ! $acknowledgeBelowCost) {
                    return $this->error(
                        'BELOW_COST_CONFIRMATION_REQUIRED',
                        'Satu atau lebih baris memiliki nilai bersih di bawah HPP modal acuan. Konfirmasi untuk melanjutkan.',
                        422,
                        ['warnings' => $preview['warnings']['below_cost_items']],
                    );
                }

                $paymentEval = $this->evaluatePayment(
                    $preview['totals']['net_total'],
                    $transferAmount,
                    $cashTendered,
                );
                if (isset($paymentEval['error'])) {
                    return $paymentEval;
                }

                // Verify active reservations & balances match every order item
                $activeReservationsByItem = $order->reservations
                    ->where('status', StockReservation::STATUS_ACTIVE)
                    ->keyBy('order_item_id');

                foreach ($order->items as $item) {
                    /** @var StockReservation|null $reservation */
                    $reservation = $activeReservationsByItem->get($item->id);
                    if ($reservation === null || (int) $reservation->reserved_pieces !== (int) $item->total_pieces) {
                        return $this->error(
                            'RESERVATION_MISMATCH',
                            'Booking stok pesanan tidak cocok dengan detail item.',
                            409,
                        );
                    }

                    /** @var Product|null $product */
                    $product = $products->get($item->product_id);
                    if (
                        $product === null
                        || (int) $product->sellable_stock < (int) $item->total_pieces
                        || (int) $product->reserved_stock < (int) $item->total_pieces
                    ) {
                        return $this->error(
                            'INSUFFICIENT_STOCK',
                            'Saldo stok atau booking tidak mencukupi untuk finalisasi.',
                            422,
                        );
                    }
                }

                $now = now();
                $sale = Sale::query()->create([
                    'sale_number' => 'SL-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'order_id' => $order->id,
                    'sales_owner_id' => $order->owner_id,
                    'sales_owner_name_snapshot' => $order->owner?->name,
                    'finalized_by' => $actor->id,
                    'customer_id' => $order->customer_id,
                    'customer_type' => $order->customer_type,
                    'customer_name_snapshot' => $order->customer_name_snapshot,
                    'gross_total' => $preview['totals']['gross_total'],
                    'discount_total' => $preview['totals']['discount_total'],
                    'net_total' => $preview['totals']['net_total'],
                    'cost_total' => $preview['totals']['cost_total'],
                    'gross_profit' => $preview['totals']['gross_profit'],
                    'payment_method' => $paymentEval['payment_method'],
                    'transfer_amount' => $paymentEval['transfer_amount'],
                    'cash_tendered' => $paymentEval['cash_tendered'],
                    'cash_applied' => $paymentEval['cash_applied'],
                    'change_amount' => $paymentEval['change_amount'],
                    'transfer_reference' => $transferReference,
                    'paid_at' => $now,
                    'finalized_at' => $now,
                    'notes' => $notes,
                ]);

                foreach ($preview['items'] as $line) {
                    SaleItem::query()->create([
                        'sale_id' => $sale->id,
                        'order_item_id' => $line['order_item_id'],
                        'product_id' => $line['product_id'],
                        'item_code_snapshot' => $line['item_code_snapshot'],
                        'product_name_snapshot' => $line['product_name_snapshot'],
                        'input_quantity' => $line['input_quantity'],
                        'input_unit' => $line['input_unit'],
                        'snapshot_pieces_per_box' => $line['snapshot_pieces_per_box'],
                        'total_pieces' => $line['total_pieces'],
                        'unit_price_snapshot' => $line['unit_price_snapshot'],
                        'gross_line_amount' => $line['gross_line_amount'],
                        'discount_amount' => $line['discount_amount'],
                        'net_line_amount' => $line['net_line_amount'],
                        'unit_cost_snapshot' => $line['latest_cost_piece'],
                        'line_cost_total' => $line['line_cost_total'],
                        'line_gross_profit' => $line['line_gross_profit'],
                    ]);
                }

                SalePayment::query()->create([
                    'sale_id' => $sale->id,
                    'payment_method' => $paymentEval['payment_method'],
                    'transfer_amount' => $paymentEval['transfer_amount'],
                    'cash_tendered' => $paymentEval['cash_tendered'],
                    'cash_applied' => $paymentEval['cash_applied'],
                    'change_amount' => $paymentEval['change_amount'],
                    'transfer_reference' => $transferReference,
                    'paid_at' => $now,
                    'recorded_by' => $actor->id,
                ]);

                $stockTransitions = [];

                foreach ($order->items as $item) {
                    /** @var Product $product */
                    $product = $products->get($item->product_id);
                    $sellableBefore = (int) $product->sellable_stock;
                    $sellableAfter = $sellableBefore - (int) $item->total_pieces;
                    $stockTransitions[] = [$product, $sellableBefore, $sellableAfter];

                    $product->sellable_stock = $sellableAfter;
                    $product->reserved_stock = ((int) $product->reserved_stock) - (int) $item->total_pieces;
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    /** @var StockReservation $reservation */
                    $reservation = $activeReservationsByItem->get($item->id);
                    $reservation->status = StockReservation::STATUS_FULFILLED;
                    $reservation->released_at = $now;
                    $reservation->released_by = $actor->id;
                    $reservation->release_reason = 'Finalisasi penjualan '.$sale->sale_number;
                    $reservation->save();

                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                        'movement_type' => 'sale',
                        'quantity_delta' => -((int) $item->total_pieces),
                        'balance_before' => $sellableBefore,
                        'balance_after' => $sellableAfter,
                        'reference_type' => 'sale',
                        'reference_id' => $sale->id,
                        'actor_id' => $actor->id,
                        'notes' => 'Penjualan '.$sale->sale_number,
                    ]);

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'order_finalized',
                    );
                }

                // Stok fisik + reservasi tiap lokasi asal alokasi
                // berkurang; alokasi menjadi consumed untuk retur.
                $this->stockLocations->consumeOrderAllocations((int) $order->id);

                $order->status = Order::STATUS_FINALIZED;
                $order->finalized_at = $now;
                $order->finalized_by = $actor->id;
                $order->version = ((int) $order->version) + 1;
                $order->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'sale',
                    'entity_id' => $sale->id,
                    'action' => 'sale.finalized',
                    'changes' => [
                        'sale_number' => $sale->sale_number,
                        'order_id' => $order->id,
                        'sales_owner_id' => $order->owner_id,
                        'gross_total' => (string) $sale->gross_total,
                        'discount_total' => (string) $sale->discount_total,
                        'net_total' => (string) $sale->net_total,
                        'payment_method' => $sale->payment_method,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_ORDER_FINALIZE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'sale',
                    'resource_id' => $sale->id,
                ]);

                $sale->load(['salesOwner', 'finalizer', 'items']);
                $this->notifyFinalized($order, $sale, $actor, $stockTransitions);

                return [
                    'sale' => $sale,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_FINALIZE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingFinalizeKey($existingKey, $payloadHash);
                }

                if (Sale::query()->where('order_id', $orderId)->exists()) {
                    return $this->error(
                        'ORDER_ALREADY_FINALIZED',
                        'Pesanan ini sudah difinalisasi sebelumnya.',
                        409,
                    );
                }
            }

            throw $e;
        }
    }

    /**
     * Notifikasi setelah finalisasi:
     * - sales pemilik: pesanannya sudah menjadi penjualan final;
     * - admin (termasuk pelaku, karena ini peringatan stok toko):
     *   stok sellable yang baru saja melewati ambang menipis/habis.
     *   Hanya transisi yang dinotifikasi agar tidak spam setiap
     *   penjualan saat stok memang sudah rendah.
     *
     * @param  list<array{0: Product, 1: int, 2: int}>  $stockTransitions
     */
    private function notifyFinalized(Order $order, Sale $sale, User $actor, array $stockTransitions): void
    {
        $ownerPrefix = $order->owner?->isAdministrator() ? '/admin' : '/sales';

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $order->owner_id,
            exceptUserId: (int) $actor->id,
            type: 'order.finalized',
            title: 'Pesanan Anda sudah difinalisasi',
            body: "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} sudah difinalisasi "
                ."oleh {$actor->name} menjadi penjualan {$sale->sale_number} senilai "
                .AppNotificationService::rupiah((string) $sale->net_total).'.',
            targetType: 'order',
            targetId: (int) $order->id,
            targetPath: "{$ownerPrefix}/pesanan/{$order->id}",
            dedupeKey: "order:{$order->id}:finalized",
            storeId: (int) $order->store_id,
        );

        // Gudang: pembayaran terkonfirmasi/final. Dilewati bila checklist
        // sudah selesai sejak tahap confirmed agar tidak jadi pekerjaan
        // ganda. Tanpa nilai uang.
        // Per lokasi ambil: hanya gudang yang checklistnya belum
        // selesai yang diingatkan (checklist store selesai tidak
        // membungkam pengingat gudang luar, dan sebaliknya).
        $involvedLocationIds = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                OrderItemStockAllocation::STATUS_RESERVED,
                OrderItemStockAllocation::STATUS_CONSUMED,
            ])
            ->distinct()
            ->pluck('stock_location_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $completedLocationIds = WarehouseChecklist::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('status', WarehouseChecklist::STATUS_COMPLETED)
            ->pluck('stock_location_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $pendingLocationIds = array_values(array_diff($involvedLocationIds, $completedLocationIds));
        if ($involvedLocationIds === [] || $pendingLocationIds !== []) {
            $this->notifications->notifyWarehouseLocationUsers(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_checklist.ready',
                title: 'Pesanan lunas, siap dicek gudang',
                body: "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
                    ."sudah final/lunas ({$sale->sale_number}) dan menunggu checklist gudang.",
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/gudang/checklist/{$order->id}",
                dedupeKey: "warehouse_checklist:{$order->id}:ready:finalized",
                orderId: (int) $order->id,
                locationIds: $involvedLocationIds === [] ? null : $pendingLocationIds,
            );
        }

        foreach ($stockTransitions as [$product, $before, $after]) {
            $threshold = AppNotificationService::LOW_STOCK_THRESHOLD;

            if ($before > 0 && $after <= 0) {
                $type = 'stock.empty';
                $title = 'Stok barang habis';
                $body = "Stok {$product->name} ({$product->item_code}) habis setelah penjualan {$sale->sale_number}.";
            } elseif ($before > $threshold && $after <= $threshold) {
                $type = 'stock.low';
                $title = 'Stok barang menipis';
                $body = "Stok {$product->name} ({$product->item_code}) tersisa {$after} pcs "
                    ."setelah penjualan {$sale->sale_number}.";
            } else {
                continue;
            }

            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: null,
                type: $type,
                title: $title,
                body: $body,
                targetType: 'product',
                targetId: (int) $product->id,
                targetPath: "/admin/barang/{$product->id}",
                dedupeKey: "stock:{$product->id}:{$type}:sale:{$sale->id}",
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $discountsInput
     * @return array<string, mixed>
     */
    private function mapDiscounts(Order $order, array $discountsInput): array
    {
        $itemsById = $order->items->keyBy('id');
        $map = [];

        foreach ($discountsInput as $entry) {
            $itemId = (int) $entry['order_item_id'];
            /** @var OrderItem|null $item */
            $item = $itemsById->get($itemId);
            if ($item === null) {
                return $this->error(
                    'VALIDATION_ERROR',
                    'Item pesanan pada daftar diskon tidak ditemukan pada pesanan ini.',
                    422,
                    ['order_item_id' => ["Order item {$itemId} tidak valid untuk pesanan ini."]],
                );
            }

            $discount = BigDecimal::of(ProductNameMatcher::formatDecimal($entry['discount_amount']))
                ->toScale(2, RoundingMode::HalfUp);
            $gross = BigDecimal::of((string) $item->line_total)->toScale(2, RoundingMode::HalfUp);

            if ($discount->isLessThan(BigDecimal::zero()) || $discount->isGreaterThan($gross)) {
                return $this->error(
                    'INVALID_DISCOUNT',
                    "Diskon baris untuk {$item->item_code_snapshot} harus antara 0.00 dan {$gross}.",
                    422,
                    ['order_item_id' => $itemId, 'gross_line_amount' => $gross->__toString()],
                );
            }

            $map[$itemId] = $discount->__toString();
        }

        return ['map' => $map];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, string>  $discountMap
     * @return array<string, mixed>
     */
    private function buildPreviewPayload(Order $order, Collection $products, array $discountMap): array
    {
        $grossTotal = BigDecimal::zero();
        $discountTotal = BigDecimal::zero();
        $netTotal = BigDecimal::zero();
        $costTotal = BigDecimal::zero();
        $hasUnsetCost = false;

        $belowCostItems = [];
        $unsetCostItems = [];
        $previewItems = [];

        foreach ($order->items as $item) {
            /** @var Product|null $product */
            $product = $products->get($item->product_id);
            $gross = BigDecimal::of((string) $item->line_total)->toScale(2, RoundingMode::HalfUp);
            $discountStr = $discountMap[$item->id] ?? '0.00';
            $discount = BigDecimal::of($discountStr)->toScale(2, RoundingMode::HalfUp);
            $net = $gross->minus($discount)->toScale(2, RoundingMode::HalfUp);

            $grossTotal = $grossTotal->plus($gross);
            $discountTotal = $discountTotal->plus($discount);
            $netTotal = $netTotal->plus($net);

            $unitCostRaw = ($product !== null && $product->latest_cost_piece !== null)
                ? (string) $product->latest_cost_piece
                : null;

            $lineCostTotalStr = null;
            $lineGrossProfitStr = null;
            $isBelowCost = false;

            if ($unitCostRaw === null) {
                $hasUnsetCost = true;
                $unsetCostItems[] = [
                    'order_item_id' => $item->id,
                    'product_id' => (int) $item->product_id,
                    'item_code' => $item->item_code_snapshot,
                    'name' => $item->product_name_snapshot,
                ];
            } else {
                $lineCostTotal = BigDecimal::of($unitCostRaw)
                    ->multipliedBy((int) $item->total_pieces)
                    ->toScale(2, RoundingMode::HalfUp);
                $lineGrossProfit = $net->minus($lineCostTotal)->toScale(2, RoundingMode::HalfUp);

                $costTotal = $costTotal->plus($lineCostTotal);
                $lineCostTotalStr = $lineCostTotal->__toString();
                $lineGrossProfitStr = $lineGrossProfit->__toString();
                $isBelowCost = $net->isLessThan($lineCostTotal);

                if ($isBelowCost) {
                    $belowCostItems[] = [
                        'order_item_id' => $item->id,
                        'product_id' => (int) $item->product_id,
                        'item_code' => $item->item_code_snapshot,
                        'name' => $item->product_name_snapshot,
                        'net_line_amount' => $net->__toString(),
                        'line_cost_total' => $lineCostTotalStr,
                    ];
                }
            }

            $previewItems[] = [
                'order_item_id' => $item->id,
                'product_id' => (int) $item->product_id,
                'item_code_snapshot' => $item->item_code_snapshot,
                'product_name_snapshot' => $item->product_name_snapshot,
                'input_quantity' => (int) $item->input_quantity,
                'input_unit' => $item->input_unit,
                'snapshot_pieces_per_box' => (int) $item->snapshot_pieces_per_box,
                'total_pieces' => (int) $item->total_pieces,
                'unit_price_snapshot' => (string) $item->unit_price_snapshot,
                'gross_line_amount' => $gross->__toString(),
                'discount_amount' => $discount->__toString(),
                'net_line_amount' => $net->__toString(),
                'latest_cost_piece' => $unitCostRaw,
                'line_cost_total' => $lineCostTotalStr,
                'line_gross_profit' => $lineGrossProfitStr,
                'below_cost' => $isBelowCost,
            ];
        }

        $fingerprintData = [
            'order_id' => $order->id,
            'order_version' => (int) $order->version,
            'products' => $products->sortBy('id')->map(static fn (Product $p): array => [
                'id' => $p->id,
                'version' => (int) $p->version,
                'latest_cost_piece' => $p->latest_cost_piece !== null ? (string) $p->latest_cost_piece : null,
            ])->values()->all(),
        ];

        $costTotalStr = $hasUnsetCost ? null : $costTotal->toScale(2, RoundingMode::HalfUp)->__toString();
        $grossProfitStr = $hasUnsetCost
            ? null
            : $netTotal->minus($costTotal)->toScale(2, RoundingMode::HalfUp)->__toString();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'version' => (int) $order->version,
            'owner' => $order->owner ? [
                'id' => $order->owner->id,
                'name' => $order->owner->name,
                'username' => $order->owner->username,
            ] : ['id' => (int) $order->owner_id],
            'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
            'customer_type' => $order->customer_type,
            'customer_name_snapshot' => $order->customer_name_snapshot,
            'preview_fingerprint' => hash('sha256', (string) json_encode($fingerprintData)),
            'items' => $previewItems,
            'totals' => [
                'gross_total' => $grossTotal->toScale(2, RoundingMode::HalfUp)->__toString(),
                'discount_total' => $discountTotal->toScale(2, RoundingMode::HalfUp)->__toString(),
                'net_total' => $netTotal->toScale(2, RoundingMode::HalfUp)->__toString(),
                'cost_total' => $costTotalStr,
                'gross_profit' => $grossProfitStr,
            ],
            'warnings' => [
                'unset_cost_items' => $unsetCostItems,
                'below_cost_items' => $belowCostItems,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluatePayment(string $netTotalStr, string $transferStr, string $cashTenderedStr): array
    {
        $netTotal = BigDecimal::of($netTotalStr)->toScale(2, RoundingMode::HalfUp);
        $transfer = BigDecimal::of($transferStr)->toScale(2, RoundingMode::HalfUp);
        $cashTendered = BigDecimal::of($cashTenderedStr)->toScale(2, RoundingMode::HalfUp);
        $zero = BigDecimal::zero()->toScale(2, RoundingMode::HalfUp);

        if ($transfer->isLessThan($zero) || $transfer->isGreaterThan($netTotal)) {
            return $this->error(
                'INVALID_PAYMENT',
                'Nominal transfer harus antara 0.00 dan total tagihan.',
                422,
            );
        }

        $cashApplied = $netTotal->minus($transfer)->toScale(2, RoundingMode::HalfUp);

        if ($cashApplied->isZero()) {
            if (! $cashTendered->isZero()) {
                return $this->error(
                    'INVALID_PAYMENT',
                    'Jika seluruh tagihan dibayar transfer, cash_tendered harus 0.00.',
                    422,
                );
            }

            return [
                'payment_method' => Sale::METHOD_TRANSFER,
                'transfer_amount' => $transfer->__toString(),
                'cash_tendered' => '0.00',
                'cash_applied' => '0.00',
                'change_amount' => '0.00',
            ];
        }

        if ($cashTendered->isLessThan($cashApplied)) {
            return $this->error(
                'INSUFFICIENT_PAYMENT',
                'Jumlah uang tunai yang diserahkan kurang dari bagian tagihan tunai.',
                422,
                [
                    'cash_applied' => $cashApplied->__toString(),
                    'cash_tendered' => $cashTendered->__toString(),
                ],
            );
        }

        $changeAmount = $cashTendered->minus($cashApplied)->toScale(2, RoundingMode::HalfUp);
        $method = $transfer->isGreaterThan($zero) ? Sale::METHOD_MIXED : Sale::METHOD_CASH;

        return [
            'payment_method' => $method,
            'transfer_amount' => $transfer->__toString(),
            'cash_tendered' => $cashTendered->__toString(),
            'cash_applied' => $cashApplied->__toString(),
            'change_amount' => $changeAmount->__toString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingFinalizeKey(IdempotencyKey $existingKey, string $payloadHash): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return $this->error(
                'IDEMPOTENCY_CONFLICT',
                'Idempotency key sudah digunakan dengan payload yang berbeda.',
                409,
            );
        }

        $sale = Sale::query()->with(['salesOwner', 'finalizer', 'items'])->findOrFail($existingKey->resource_id);

        return [
            'sale' => $sale,
            'idempotent_replay' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function error(string $code, string $message, int $status, array $details = []): array
    {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
                'status' => $status,
                'details' => $details,
            ],
        ];
    }
}

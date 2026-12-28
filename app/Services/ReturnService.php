<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnInspection;
use App\Models\SalesReturnInspectionItem;
use App\Models\SalesReturnItem;
use App\Models\SalesReturnRefund;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\InventoryBroadcaster;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReturnService
{
    public function __construct(
        private readonly AppNotificationService $notifications,
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * Build returnable summary and line breakdown for a finalized sale (read-only).
     *
     * @return array<string, mixed>
     */
    public function getReturnableSale(int $saleId): array
    {
        $sale = Sale::query()
            ->with(['salesOwner', 'items' => fn ($q) => $q->orderBy('id'), 'returns'])
            ->find($saleId);

        if ($sale === null) {
            return $this->error('SALE_NOT_FOUND', 'Penjualan final tidak ditemukan.', 404);
        }

        $returnedBySaleItem = $this->summarizeReturnedBySaleItem($sale->items->pluck('id')->all(), lock: false);

        $lines = $sale->items->map(function (SaleItem $item) use ($returnedBySaleItem): array {
            $returned = $returnedBySaleItem[$item->id] ?? [
                'returned_pieces' => 0,
                'gross_return_cents' => 0,
                'net_refund_cents' => 0,
            ];
            $soldPieces = (int) $item->total_pieces;
            $remainingPieces = max(0, $soldPieces - $returned['returned_pieces']);

            return [
                'sale_item_id' => $item->id,
                'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                'item_code_snapshot' => $item->item_code_snapshot,
                'product_name_snapshot' => $item->product_name_snapshot,
                'input_quantity' => (int) $item->input_quantity,
                'input_unit' => $item->input_unit,
                'snapshot_pieces_per_box' => (int) $item->snapshot_pieces_per_box,
                'sold_pieces' => $soldPieces,
                'previously_returned_pieces' => $returned['returned_pieces'],
                'remaining_returnable_pieces' => $remainingPieces,
                'original_gross_line_amount' => (string) $item->gross_line_amount,
                'original_discount_amount' => (string) $item->discount_amount,
                'original_net_line_amount' => (string) $item->net_line_amount,
                'unit_cost_snapshot' => (string) $item->unit_cost_snapshot,
            ];
        })->all();

        return [
            'sale' => $this->buildSaleReturnSummary($sale),
            'lines' => $lines,
        ];
    }

    /**
     * Preview return calculation without mutating stock or creating records.
     *
     * @param  array<int, array{sale_item_id: int, return_pieces: int}>  $requestedItems
     * @return array<string, mixed>
     */
    public function preview(int $saleId, array $requestedItems): array
    {
        $sale = Sale::query()
            ->with(['salesOwner', 'items' => fn ($q) => $q->orderBy('id'), 'returns'])
            ->find($saleId);

        if ($sale === null) {
            return $this->error('SALE_NOT_FOUND', 'Penjualan final tidak ditemukan.', 404);
        }

        return $this->buildPreviewFromSale($sale, $requestedItems, lock: false);
    }

    /**
     * Post an immutable sales return and move returned qty into return_pending_inspection.
     *
     * @param  array<int, array{sale_item_id: int, return_pieces: int}>  $requestedItems
     * @return array<string, mixed>
     */
    public function postReturn(
        int $saleId,
        string $idempotencyKey,
        string $previewFingerprint,
        string $reason,
        ?string $notes,
        array $requestedItems,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = collect($requestedItems)
            ->map(fn (array $item): array => [
                'sale_item_id' => (int) $item['sale_item_id'],
                'return_pieces' => (int) $item['return_pieces'],
            ])
            ->sortBy('sale_item_id')
            ->values()
            ->all();

        $payloadHash = hash('sha256', (string) json_encode([
            'sale_id' => $saleId,
            'reason' => trim($reason),
            'notes' => $notes !== null ? trim($notes) : null,
            'items' => $normalizedItems,
        ]));

        try {
            return DB::transaction(function () use (
                $saleId,
                $idempotencyKey,
                $previewFingerprint,
                $reason,
                $notes,
                $normalizedItems,
                $payloadHash,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }

                $sale = Sale::query()
                    ->with(['salesOwner', 'returns'])
                    ->lockForUpdate()
                    ->find($saleId);

                if ($sale === null) {
                    return $this->error('SALE_NOT_FOUND', 'Penjualan final tidak ditemukan.', 404);
                }

                $saleItems = SaleItem::query()
                    ->where('sale_id', $sale->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $sale->setRelation('items', $saleItems);

                $productIds = $saleItems->pluck('product_id')->unique()->sort()->values()->all();
                $products = Product::query()
                    ->withTrashed()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $preview = $this->buildPreviewFromSale($sale, $normalizedItems, lock: true);
                if (isset($preview['error'])) {
                    return $preview;
                }

                if ($preview['preview_fingerprint'] !== $previewFingerprint) {
                    return $this->error(
                        'RETURN_PREVIEW_STALE',
                        'Data retur atau stok terjual berubah sejak preview. Silakan tinjau ulang preview terbaru.',
                        409,
                        ['preview' => $preview]
                    );
                }

                foreach ($preview['lines'] as $line) {
                    if ($line['product_id'] === null || ! $products->has((int) $line['product_id'])) {
                        return $this->error(
                            'PRODUCT_DELETED',
                            "Barang {$line['item_code_snapshot']} sudah dihapus permanen dari katalog sehingga retur stoknya tidak bisa diproses. Riwayat penjualan tetap tersimpan sebagai snapshot.",
                            422,
                            ['item_code_snapshot' => $line['item_code_snapshot']],
                        );
                    }
                }

                $now = now();
                $totals = $preview['totals'];
                $refundDueCents = $this->toCents($totals['refund_due']);

                $salesReturn = SalesReturn::query()->create([
                    'return_number' => 'RTN-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'sale_id' => $sale->id,
                    'order_id' => $sale->order_id,
                    'sales_owner_id' => $sale->sales_owner_id,
                    'sales_owner_name_snapshot' => $sale->sales_owner_name_snapshot ?? $sale->salesOwner?->name,
                    'customer_id' => $sale->customer_id,
                    'customer_type' => $sale->customer_type,
                    'customer_name_snapshot' => $sale->customer_name_snapshot,
                    'reason' => trim($reason),
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                    'status' => SalesReturn::STATUS_POSTED,
                    'inspection_status' => SalesReturn::INSPECTION_PENDING,
                    'refund_status' => $refundDueCents === 0 ? SalesReturn::REFUND_NOT_REQUIRED : SalesReturn::REFUND_PENDING,
                    'gross_return_total' => $totals['gross_return_total'],
                    'discount_allocated_total' => $totals['discount_allocated_total'],
                    'refund_due' => $totals['refund_due'],
                    'refund_paid' => '0.00',
                    'cost_reversal_total' => $totals['cost_reversal_total'],
                    'total_returned_pieces' => (int) $totals['total_returned_pieces'],
                    'total_inspected_pieces' => 0,
                    'total_sellable_restored_pieces' => 0,
                    'total_unsellable_pieces' => 0,
                    'version' => 1,
                    'created_by' => $actor->id,
                    'posted_at' => $now,
                ]);

                $piecesByProduct = [];
                foreach ($preview['lines'] as $line) {
                    SalesReturnItem::query()->create([
                        'sales_return_id' => $salesReturn->id,
                        'sale_item_id' => $line['sale_item_id'],
                        'product_id' => $line['product_id'],
                        'item_code_snapshot' => $line['item_code_snapshot'],
                        'product_name_snapshot' => $line['product_name_snapshot'],
                        'sold_pieces' => $line['sold_pieces'],
                        'returned_pieces' => $line['return_pieces'],
                        'inspected_pieces' => 0,
                        'sellable_restored_pieces' => 0,
                        'unsellable_pieces' => 0,
                        'gross_return_amount' => $line['gross_return_amount'],
                        'discount_allocated' => $line['discount_allocated'],
                        'net_refund_amount' => $line['net_refund_amount'],
                        'unit_cost_snapshot' => $line['unit_cost_snapshot'],
                        'cost_reversal_amount' => $line['cost_reversal_amount'],
                    ]);

                    $pid = (int) $line['product_id'];
                    $piecesByProduct[$pid] = ($piecesByProduct[$pid] ?? 0) + (int) $line['return_pieces'];
                }

                ksort($piecesByProduct);
                foreach ($piecesByProduct as $pid => $qty) {
                    /** @var Product|null $product */
                    $product = $products->get($pid);
                    if ($product === null) {
                        return $this->error('PRODUCT_NOT_FOUND', 'Produk pada transaksi asal tidak ditemukan.', 404);
                    }

                    $before = (int) ($product->return_pending_inspection_stock ?? 0);
                    $after = $before + $qty;
                    $product->return_pending_inspection_stock = $after;
                    $product->has_stock_history = true;
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => StockMovement::BUCKET_RETURN_PENDING_INSPECTION,
                        'movement_type' => 'return_received',
                        'quantity_delta' => $qty,
                        'balance_before' => $before,
                        'balance_after' => $after,
                        'reference_type' => 'sales_return',
                        'reference_id' => $salesReturn->id,
                        'actor_id' => $actor->id,
                        'notes' => 'Retur penjualan '.$salesReturn->return_number,
                    ]);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'sales_return',
                    'entity_id' => $salesReturn->id,
                    'action' => 'sales_return.posted',
                    'changes' => [
                        'return_number' => $salesReturn->return_number,
                        'sale_id' => $sale->id,
                        'sale_number' => $sale->sale_number,
                        'total_returned_pieces' => $salesReturn->total_returned_pieces,
                        'refund_due' => (string) $salesReturn->refund_due,
                        'refund_status' => $salesReturn->refund_status,
                        'cost_reversal_total' => (string) $salesReturn->cost_reversal_total,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_RETURN_CREATE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'sales_return',
                    'resource_id' => $salesReturn->id,
                ]);

                $salesReturn->load(['sale', 'salesOwner', 'creator', 'items', 'refund', 'inspections.items', 'inspections.inspector']);
                $this->notifyReturnCreated($salesReturn, $actor);

                return [
                    'sales_return' => $salesReturn,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Record manual full refund settlement for a posted return.
     *
     * @return array<string, mixed>
     */
    public function recordRefund(
        int $returnId,
        string $idempotencyKey,
        int $expectedVersion,
        string $cashAmount,
        string $transferAmount,
        ?string $transferReference,
        ?string $notes,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $cashCents = $this->toCents($cashAmount);
        $transferCents = $this->toCents($transferAmount);
        $cleanRef = $transferReference !== null && trim($transferReference) !== '' ? trim($transferReference) : null;
        $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        $payloadHash = hash('sha256', (string) json_encode([
            'sales_return_id' => $returnId,
            'cash_amount' => $this->fromCents($cashCents),
            'transfer_amount' => $this->fromCents($transferCents),
            'transfer_reference' => $cleanRef,
            'notes' => $cleanNotes,
        ]));

        try {
            return DB::transaction(function () use (
                $returnId,
                $idempotencyKey,
                $expectedVersion,
                $cashCents,
                $transferCents,
                $cleanRef,
                $cleanNotes,
                $payloadHash,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_REFUND)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }

                $salesReturn = SalesReturn::query()->lockForUpdate()->find($returnId);
                if ($salesReturn === null) {
                    return $this->error('RETURN_NOT_FOUND', 'Dokumen retur tidak ditemukan.', 404);
                }

                if ($salesReturn->refund_status === SalesReturn::REFUND_NOT_REQUIRED) {
                    return $this->error('REFUND_NOT_REQUIRED', 'Retur ini memiliki nilai refund nol dan tidak memerlukan pencatatan refund.', 422);
                }

                if ($salesReturn->refund_status === SalesReturn::REFUND_SETTLED
                    || SalesReturnRefund::query()->where('sales_return_id', $salesReturn->id)->exists()
                ) {
                    return $this->error('RETURN_ALREADY_REFUNDED', 'Refund untuk retur ini sudah dicatat sebelumnya.', 409);
                }

                if ((int) $salesReturn->version !== $expectedVersion) {
                    $salesReturn->load(['sale', 'salesOwner', 'creator', 'items', 'refund', 'inspections.items', 'inspections.inspector']);

                    return $this->error(
                        'VERSION_CONFLICT',
                        'Dokumen retur telah berubah. Muat ulang detail retur terbaru.',
                        409,
                        ['current_return' => $salesReturn->toApiArray(includeCost: true, includeDetails: true)]
                    );
                }

                $refundDueCents = $this->toCents((string) $salesReturn->refund_due);
                if ($cashCents < 0 || $transferCents < 0 || ($cashCents + $transferCents) !== $refundDueCents) {
                    return $this->error(
                        'INVALID_REFUND_AMOUNT',
                        'Total cash dan transfer refund harus tepat sama dengan refund_due.',
                        422,
                        [
                            'refund_due' => (string) $salesReturn->refund_due,
                            'submitted_total' => $this->fromCents($cashCents + $transferCents),
                        ]
                    );
                }

                $method = match (true) {
                    $cashCents > 0 && $transferCents > 0 => SalesReturnRefund::METHOD_MIXED,
                    $transferCents > 0 => SalesReturnRefund::METHOD_TRANSFER,
                    default => SalesReturnRefund::METHOD_CASH,
                };

                $now = now();
                $refund = SalesReturnRefund::query()->create([
                    'refund_number' => 'RFD-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'sales_return_id' => $salesReturn->id,
                    'refund_method' => $method,
                    'amount_total' => (string) $salesReturn->refund_due,
                    'cash_amount' => $this->fromCents($cashCents),
                    'transfer_amount' => $this->fromCents($transferCents),
                    'transfer_reference' => $cleanRef,
                    'notes' => $cleanNotes,
                    'recorded_by' => $actor->id,
                    'settled_at' => $now,
                ]);

                $salesReturn->refund_paid = $salesReturn->refund_due;
                $salesReturn->refund_status = SalesReturn::REFUND_SETTLED;
                $salesReturn->version = ((int) $salesReturn->version) + 1;
                $salesReturn->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'sales_return',
                    'entity_id' => $salesReturn->id,
                    'action' => 'sales_return.refund_settled',
                    'changes' => [
                        'return_number' => $salesReturn->return_number,
                        'refund_number' => $refund->refund_number,
                        'refund_method' => $method,
                        'cash_amount' => $refund->cash_amount,
                        'transfer_amount' => $refund->transfer_amount,
                        'amount_total' => $refund->amount_total,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_RETURN_REFUND,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'sales_return',
                    'resource_id' => $salesReturn->id,
                ]);

                $salesReturn->load(['sale', 'salesOwner', 'creator', 'items', 'refund.recorder', 'inspections.items', 'inspections.inspector']);
                $this->notifyReturnRefunded($salesReturn, $actor);

                return [
                    'sales_return' => $salesReturn,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_REFUND)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }

                if (SalesReturnRefund::query()->where('sales_return_id', $returnId)->exists()) {
                    return $this->error('RETURN_ALREADY_REFUNDED', 'Refund untuk retur ini sudah dicatat sebelumnya.', 409);
                }
            }

            throw $e;
        }
    }

    /**
     * Inspect returned items (partial or full) from return_pending_inspection into sellable and/or unsellable.
     *
     * @param  array<int, array{sales_return_item_id: int, sellable_pieces: int, unsellable_pieces: int, condition_notes?: string|null}>  $items
     * @return array<string, mixed>
     */
    public function inspect(
        int $returnId,
        string $idempotencyKey,
        int $expectedVersion,
        string $notes,
        array $items,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = collect($items)
            ->map(fn (array $item): array => [
                'sales_return_item_id' => (int) $item['sales_return_item_id'],
                'sellable_pieces' => (int) $item['sellable_pieces'],
                'unsellable_pieces' => (int) $item['unsellable_pieces'],
                'condition_notes' => isset($item['condition_notes']) && trim((string) $item['condition_notes']) !== ''
                    ? trim((string) $item['condition_notes'])
                    : null,
            ])
            ->sortBy('sales_return_item_id')
            ->values()
            ->all();

        $payloadHash = hash('sha256', (string) json_encode([
            'sales_return_id' => $returnId,
            'notes' => trim($notes),
            'items' => $normalizedItems,
        ]));

        try {
            return DB::transaction(function () use (
                $returnId,
                $idempotencyKey,
                $expectedVersion,
                $notes,
                $normalizedItems,
                $payloadHash,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_INSPECT)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }

                $salesReturn = SalesReturn::query()->lockForUpdate()->find($returnId);
                if ($salesReturn === null) {
                    return $this->error('RETURN_NOT_FOUND', 'Dokumen retur tidak ditemukan.', 404);
                }

                if ((int) $salesReturn->version !== $expectedVersion) {
                    $salesReturn->load(['sale', 'salesOwner', 'creator', 'items', 'refund', 'inspections.items', 'inspections.inspector']);

                    return $this->error(
                        'VERSION_CONFLICT',
                        'Dokumen retur telah berubah. Muat ulang detail retur terbaru.',
                        409,
                        ['current_return' => $salesReturn->toApiArray(includeCost: true, includeDetails: true)]
                    );
                }

                $returnItems = SalesReturnItem::query()
                    ->where('sales_return_id', $salesReturn->id)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $seenIds = [];
                $productIds = [];
                foreach ($normalizedItems as $entry) {
                    $itemId = $entry['sales_return_item_id'];
                    if (isset($seenIds[$itemId])) {
                        return $this->error('DUPLICATE_RETURN_ITEM', 'Item retur tidak boleh duplikat dalam satu inspeksi.', 422);
                    }
                    $seenIds[$itemId] = true;

                    /** @var SalesReturnItem|null $returnItem */
                    $returnItem = $returnItems->get($itemId);
                    if ($returnItem === null) {
                        return $this->error('RETURN_ITEM_NOT_FOUND', 'Item retur tidak ditemukan pada dokumen ini.', 422);
                    }

                    $total = $entry['sellable_pieces'] + $entry['unsellable_pieces'];
                    if ($entry['sellable_pieces'] < 0 || $entry['unsellable_pieces'] < 0 || $total <= 0) {
                        return $this->error('INVALID_INSPECTION_QTY', 'Jumlah inspeksi harus lebih dari 0 pcs.', 422);
                    }

                    $remainingPending = $returnItem->remainingPendingPieces();
                    if ($total > $remainingPending) {
                        return $this->error(
                            'INSPECTION_QTY_EXCEEDED',
                            'Jumlah inspeksi melebihi sisa barang yang menunggu pemeriksaan.',
                            422,
                            [
                                'sales_return_item_id' => $itemId,
                                'remaining_pending_pieces' => $remainingPending,
                                'requested_pieces' => $total,
                            ]
                        );
                    }

                    if ($returnItem->product_id === null) {
                        return $this->error(
                            'PRODUCT_DELETED',
                            "Barang {$returnItem->item_code_snapshot} sudah dihapus permanen sehingga inspeksi retur tidak bisa mengembalikan stoknya.",
                            422,
                        );
                    }

                    $productIds[] = (int) $returnItem->product_id;
                }

                $productIds = array_values(array_unique($productIds));
                sort($productIds);

                $products = Product::query()
                    ->withTrashed()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $now = now();
                $inspection = SalesReturnInspection::query()->create([
                    'inspection_number' => 'INSP-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'sales_return_id' => $salesReturn->id,
                    'notes' => trim($notes),
                    'inspected_by' => $actor->id,
                    'inspected_at' => $now,
                ]);

                $totalInspectedDelta = 0;
                $totalSellableDelta = 0;
                $totalUnsellableDelta = 0;

                foreach ($normalizedItems as $entry) {
                    /** @var SalesReturnItem $returnItem */
                    $returnItem = $returnItems->get($entry['sales_return_item_id']);
                    /** @var Product|null $product */
                    $product = $products->get((int) $returnItem->product_id);
                    if ($product === null) {
                        return $this->error('PRODUCT_NOT_FOUND', 'Produk terkait tidak ditemukan.', 404);
                    }

                    $sellable = $entry['sellable_pieces'];
                    $unsellable = $entry['unsellable_pieces'];
                    $total = $sellable + $unsellable;

                    $pendingBefore = (int) ($product->return_pending_inspection_stock ?? 0);
                    if ($pendingBefore < $total) {
                        return $this->error(
                            'INSUFFICIENT_PENDING_INSPECTION_STOCK',
                            'Saldo menunggu pemeriksaan tidak mencukupi.',
                            422
                        );
                    }

                    $pairGroupId = (string) Str::uuid();
                    $pendingAfter = $pendingBefore - $total;
                    $product->return_pending_inspection_stock = $pendingAfter;

                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => StockMovement::BUCKET_RETURN_PENDING_INSPECTION,
                        'movement_type' => 'return_inspection_out',
                        'quantity_delta' => -$total,
                        'balance_before' => $pendingBefore,
                        'balance_after' => $pendingAfter,
                        'reference_type' => 'sales_return_inspection',
                        'reference_id' => $inspection->id,
                        'pair_group_id' => $pairGroupId,
                        'actor_id' => $actor->id,
                        'notes' => $inspection->notes,
                    ]);

                    if ($sellable > 0) {
                        $sellableBefore = (int) $product->sellable_stock;
                        $sellableAfter = $sellableBefore + $sellable;

                        // Stok sellable kembali ke lokasi asal alokasi
                        // penjualan (store/gudang luar), bukan asal
                        // masuk lokasi store. Restock lokasi WAJIB sebelum
                        // agregat sellable_stock dinaikkan: rekonsiliasi
                        // ensureProductRows menyerap selisih agregat vs
                        // rincian lokasi ke lokasi store, jadi urutan
                        // terbalik menghitung qty retur dua kali.
                        $saleItem = SaleItem::query()->find($returnItem->sale_item_id);
                        $this->stockLocations->restockReturnedToOrigin(
                            $product,
                            $saleItem?->order_item_id !== null ? (int) $saleItem->order_item_id : null,
                            $sellable,
                        );

                        $product->sellable_stock = $sellableAfter;

                        StockMovement::query()->create([
                            'product_id' => $product->id,
                            'item_code_snapshot' => $product->item_code,
                            'product_name_snapshot' => $product->name,
                            'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                            'movement_type' => 'return_inspection_sellable',
                            'quantity_delta' => $sellable,
                            'balance_before' => $sellableBefore,
                            'balance_after' => $sellableAfter,
                            'reference_type' => 'sales_return_inspection',
                            'reference_id' => $inspection->id,
                            'pair_group_id' => $pairGroupId,
                            'actor_id' => $actor->id,
                            'notes' => $inspection->notes,
                        ]);
                    }

                    if ($unsellable > 0) {
                        $unsellableBefore = (int) $product->unsellable_stock;
                        $unsellableAfter = $unsellableBefore + $unsellable;
                        $product->unsellable_stock = $unsellableAfter;

                        StockMovement::query()->create([
                            'product_id' => $product->id,
                            'item_code_snapshot' => $product->item_code,
                            'product_name_snapshot' => $product->name,
                            'stock_bucket' => StockMovement::BUCKET_UNSELLABLE,
                            'movement_type' => 'return_inspection_unsellable',
                            'quantity_delta' => $unsellable,
                            'balance_before' => $unsellableBefore,
                            'balance_after' => $unsellableAfter,
                            'reference_type' => 'sales_return_inspection',
                            'reference_id' => $inspection->id,
                            'pair_group_id' => $pairGroupId,
                            'actor_id' => $actor->id,
                            'notes' => $inspection->notes,
                        ]);
                    }

                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    if ($sellable > 0) {
                        InventoryBroadcaster::dispatchAfterCommit(
                            $product->id,
                            (int) $product->inventory_revision,
                            'return_inspection_sellable'
                        );
                    }

                    SalesReturnInspectionItem::query()->create([
                        'sales_return_inspection_id' => $inspection->id,
                        'sales_return_item_id' => $returnItem->id,
                        'product_id' => $product->id,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'sellable_pieces' => $sellable,
                        'unsellable_pieces' => $unsellable,
                        'condition_notes' => $entry['condition_notes'],
                    ]);

                    $returnItem->inspected_pieces = ((int) $returnItem->inspected_pieces) + $total;
                    $returnItem->sellable_restored_pieces = ((int) $returnItem->sellable_restored_pieces) + $sellable;
                    $returnItem->unsellable_pieces = ((int) $returnItem->unsellable_pieces) + $unsellable;
                    $returnItem->save();

                    $totalInspectedDelta += $total;
                    $totalSellableDelta += $sellable;
                    $totalUnsellableDelta += $unsellable;
                }

                $salesReturn->total_inspected_pieces = ((int) $salesReturn->total_inspected_pieces) + $totalInspectedDelta;
                $salesReturn->total_sellable_restored_pieces = ((int) $salesReturn->total_sellable_restored_pieces) + $totalSellableDelta;
                $salesReturn->total_unsellable_pieces = ((int) $salesReturn->total_unsellable_pieces) + $totalUnsellableDelta;
                $salesReturn->inspection_status = $salesReturn->total_inspected_pieces >= $salesReturn->total_returned_pieces
                    ? SalesReturn::INSPECTION_COMPLETED
                    : SalesReturn::INSPECTION_PARTIAL;
                $salesReturn->version = ((int) $salesReturn->version) + 1;
                $salesReturn->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'sales_return',
                    'entity_id' => $salesReturn->id,
                    'action' => 'sales_return.inspected',
                    'changes' => [
                        'return_number' => $salesReturn->return_number,
                        'inspection_number' => $inspection->inspection_number,
                        'inspected_pieces' => $totalInspectedDelta,
                        'sellable_restored_pieces' => $totalSellableDelta,
                        'unsellable_pieces' => $totalUnsellableDelta,
                        'inspection_status' => $salesReturn->inspection_status,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_RETURN_INSPECT,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'sales_return',
                    'resource_id' => $salesReturn->id,
                ]);

                $salesReturn->load(['sale', 'salesOwner', 'creator', 'items', 'refund.recorder', 'inspections.items', 'inspections.inspector']);
                $this->notifyReturnInspected($salesReturn, $actor, $totalInspectedDelta);

                return [
                    'sales_return' => $salesReturn,
                    'inspection' => $inspection->load(['inspector', 'items']),
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_RETURN_INSPECT)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReturnKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Retur baru diposting (rute admin): admin lain diberi tahu ada
     * pemeriksaan (dan pengembalian uang bila refund masih pending)
     * yang menunggu, sales pemilik penjualan diberi tahu returnya
     * tercatat. Satu notifikasi gabungan per penerima.
     */
    private function notifyReturnCreated(SalesReturn $salesReturn, User $actor): void
    {
        $refundNote = $salesReturn->refund_status === SalesReturn::REFUND_PENDING
            ? ' Pengembalian uang sebesar '.AppNotificationService::rupiah((string) $salesReturn->refund_due).' juga menunggu dicatat.'
            : '';
        $summary = "Retur {$salesReturn->return_number} dari {$salesReturn->customer_name_snapshot} "
            ."({$salesReturn->total_returned_pieces} pcs) diposting oleh {$actor->name}.";

        $this->notifications->notifyAdmins(
            storeId: (int) $salesReturn->store_id,
            exceptUserId: (int) $actor->id,
            type: 'return.created',
            title: 'Retur baru menunggu pemeriksaan',
            body: $summary.' Barang menunggu pemeriksaan.'.$refundNote,
            targetType: 'sales_return',
            targetId: (int) $salesReturn->id,
            targetPath: "/admin/retur/{$salesReturn->id}",
            dedupeKey: "return:{$salesReturn->id}:created",
        );

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $salesReturn->sales_owner_id,
            exceptUserId: (int) $actor->id,
            type: 'return.created',
            title: 'Retur penjualan Anda tercatat',
            body: $summary.' Barang menunggu pemeriksaan.'.$refundNote,
            targetType: 'sales_return',
            targetId: (int) $salesReturn->id,
            targetPath: $this->returnPathForOwner($salesReturn),
            dedupeKey: "return:{$salesReturn->id}:created",
            storeId: (int) $salesReturn->store_id,
        );
    }

    private function notifyReturnRefunded(SalesReturn $salesReturn, User $actor): void
    {
        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $salesReturn->sales_owner_id,
            exceptUserId: (int) $actor->id,
            type: 'return.refunded',
            title: 'Pengembalian uang retur dicatat',
            body: "Pengembalian uang retur {$salesReturn->return_number} sebesar "
                .AppNotificationService::rupiah((string) $salesReturn->refund_due)
                ." sudah dicatat oleh {$actor->name}.",
            targetType: 'sales_return',
            targetId: (int) $salesReturn->id,
            targetPath: $this->returnPathForOwner($salesReturn),
            dedupeKey: "return:{$salesReturn->id}:refunded",
            storeId: (int) $salesReturn->store_id,
        );
    }

    private function notifyReturnInspected(SalesReturn $salesReturn, User $actor, int $inspectedDelta): void
    {
        $completed = $salesReturn->inspection_status === SalesReturn::INSPECTION_COMPLETED;

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $salesReturn->sales_owner_id,
            exceptUserId: (int) $actor->id,
            type: 'return.inspected',
            title: $completed ? 'Pemeriksaan retur selesai' : 'Pemeriksaan retur tercatat',
            body: "Pemeriksaan retur {$salesReturn->return_number} oleh {$actor->name}: "
                ."{$inspectedDelta} pcs diperiksa, total {$salesReturn->total_inspected_pieces} dari "
                ."{$salesReturn->total_returned_pieces} pcs"
                .($completed ? ' (selesai).' : ' (masih ada sisa menunggu pemeriksaan).'),
            targetType: 'sales_return',
            targetId: (int) $salesReturn->id,
            targetPath: $this->returnPathForOwner($salesReturn),
            dedupeKey: "return:{$salesReturn->id}:inspected:v{$salesReturn->version}",
            storeId: (int) $salesReturn->store_id,
        );
    }

    private function returnPathForOwner(SalesReturn $salesReturn): string
    {
        $prefix = $salesReturn->salesOwner?->isAdministrator() ? '/admin' : '/sales';

        return "{$prefix}/retur/{$salesReturn->id}";
    }

    /**
     * @param  array<int, array{sale_item_id: int, return_pieces: int}>  $requestedItems
     * @return array<string, mixed>
     */
    private function buildPreviewFromSale(Sale $sale, array $requestedItems, bool $lock): array
    {
        if ($requestedItems === []) {
            return $this->error('EMPTY_RETURN_ITEMS', 'Minimal satu item harus dipilih untuk retur.', 422);
        }

        $saleItemsById = $sale->items->keyBy('id');
        $returnedBySaleItem = $this->summarizeReturnedBySaleItem($saleItemsById->keys()->all(), $lock);

        $seen = [];
        $lines = [];
        $fingerprintState = [];

        $grossTotalCents = 0;
        $discountTotalCents = 0;
        $refundDueCents = 0;
        $costReversalCents = 0;
        $totalReturnedPieces = 0;

        foreach ($requestedItems as $entry) {
            $saleItemId = (int) $entry['sale_item_id'];
            $returnPieces = (int) $entry['return_pieces'];

            if (isset($seen[$saleItemId])) {
                return $this->error('DUPLICATE_SALE_ITEM', 'Item penjualan tidak boleh duplikat dalam satu dokumen retur.', 422);
            }
            $seen[$saleItemId] = true;

            /** @var SaleItem|null $saleItem */
            $saleItem = $saleItemsById->get($saleItemId);
            if ($saleItem === null) {
                return $this->error('SALE_ITEM_NOT_FOUND', 'Baris item tidak ditemukan pada penjualan asal.', 422);
            }

            if ($returnPieces <= 0) {
                return $this->error('INVALID_RETURN_QTY', 'Jumlah retur harus integer positif.', 422);
            }

            $soldPieces = (int) $saleItem->total_pieces;
            $prev = $returnedBySaleItem[$saleItemId] ?? [
                'returned_pieces' => 0,
                'gross_return_cents' => 0,
                'net_refund_cents' => 0,
            ];
            $remainingPieces = max(0, $soldPieces - $prev['returned_pieces']);

            if ($returnPieces > $remainingPieces) {
                return $this->error(
                    'RETURN_QTY_EXCEEDED',
                    'Jumlah retur melebihi sisa qty terjual yang dapat diretur.',
                    422,
                    [
                        'sale_item_id' => $saleItemId,
                        'sold_pieces' => $soldPieces,
                        'previously_returned_pieces' => $prev['returned_pieces'],
                        'remaining_returnable_pieces' => $remainingPieces,
                        'requested_return_pieces' => $returnPieces,
                    ]
                );
            }

            $origGrossCents = $this->toCents((string) $saleItem->gross_line_amount);
            $origNetCents = $this->toCents((string) $saleItem->net_line_amount);
            $unitCostCents = $this->toCents((string) $saleItem->unit_cost_snapshot);

            $cumPieces = $prev['returned_pieces'] + $returnPieces;
            $cumGrossTarget = $this->roundHalfUpRatio($origGrossCents, $cumPieces, $soldPieces);
            $cumNetTarget = $this->roundHalfUpRatio($origNetCents, $cumPieces, $soldPieces);

            $grossReturnCents = $cumGrossTarget - $prev['gross_return_cents'];
            $netRefundCents = $cumNetTarget - $prev['net_refund_cents'];
            $discountAllocatedCents = $grossReturnCents - $netRefundCents;
            $lineCostReversalCents = $unitCostCents * $returnPieces;

            $grossTotalCents += $grossReturnCents;
            $discountTotalCents += $discountAllocatedCents;
            $refundDueCents += $netRefundCents;
            $costReversalCents += $lineCostReversalCents;
            $totalReturnedPieces += $returnPieces;

            $fingerprintState[] = [
                'sale_item_id' => $saleItemId,
                'already_returned_pieces' => $prev['returned_pieces'],
                'return_pieces' => $returnPieces,
            ];

            $lines[] = [
                'sale_item_id' => $saleItemId,
                'product_id' => $saleItem->product_id !== null ? (int) $saleItem->product_id : null,
                'item_code_snapshot' => $saleItem->item_code_snapshot,
                'product_name_snapshot' => $saleItem->product_name_snapshot,
                'sold_pieces' => $soldPieces,
                'previously_returned_pieces' => $prev['returned_pieces'],
                'remaining_returnable_pieces' => $remainingPieces,
                'return_pieces' => $returnPieces,
                'gross_return_amount' => $this->fromCents($grossReturnCents),
                'discount_allocated' => $this->fromCents($discountAllocatedCents),
                'net_refund_amount' => $this->fromCents($netRefundCents),
                'unit_cost_snapshot' => (string) $saleItem->unit_cost_snapshot,
                'cost_reversal_amount' => $this->fromCents($lineCostReversalCents),
            ];
        }

        usort($fingerprintState, fn (array $a, array $b): int => $a['sale_item_id'] <=> $b['sale_item_id']);
        $fingerprint = hash('sha256', (string) json_encode([
            'sale_id' => $sale->id,
            'state' => $fingerprintState,
        ]));

        return [
            'sale' => $this->buildSaleReturnSummary($sale),
            'rounding_rule' => 'cumulative_half_up_to_cents_with_discount_residual',
            'lines' => $lines,
            'totals' => [
                'total_returned_pieces' => $totalReturnedPieces,
                'gross_return_total' => $this->fromCents($grossTotalCents),
                'discount_allocated_total' => $this->fromCents($discountTotalCents),
                'refund_due' => $this->fromCents($refundDueCents),
                'refund_required' => $refundDueCents > 0,
                'cost_reversal_total' => $this->fromCents($costReversalCents),
            ],
            'preview_fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param  list<int>  $saleItemIds
     * @return array<int, array{returned_pieces: int, gross_return_cents: int, net_refund_cents: int}>
     */
    private function summarizeReturnedBySaleItem(array $saleItemIds, bool $lock): array
    {
        if ($saleItemIds === []) {
            return [];
        }

        $query = SalesReturnItem::query()->whereIn('sale_item_id', $saleItemIds);
        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->get();
        $summary = [];

        foreach ($rows as $row) {
            $sid = (int) $row->sale_item_id;
            if (! isset($summary[$sid])) {
                $summary[$sid] = [
                    'returned_pieces' => 0,
                    'gross_return_cents' => 0,
                    'net_refund_cents' => 0,
                ];
            }

            $summary[$sid]['returned_pieces'] += (int) $row->returned_pieces;
            $summary[$sid]['gross_return_cents'] += $this->toCents((string) $row->gross_return_amount);
            $summary[$sid]['net_refund_cents'] += $this->toCents((string) $row->net_refund_amount);
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSaleReturnSummary(Sale $sale): array
    {
        $grossSaleCents = $this->toCents((string) $sale->net_total);
        $postedReturnCents = 0;
        $refundPaidCents = 0;

        foreach ($sale->returns as $ret) {
            $postedReturnCents += $this->toCents((string) $ret->refund_due);
            $refundPaidCents += $this->toCents((string) $ret->refund_paid);
        }

        $netSalesCents = max(0, $grossSaleCents - $postedReturnCents);
        $pendingRefundCents = max(0, $postedReturnCents - $refundPaidCents);

        return [
            'id' => $sale->id,
            'sale_number' => $sale->sale_number,
            'order_id' => (int) $sale->order_id,
            'customer_name_snapshot' => $sale->customer_name_snapshot,
            'customer_type' => $sale->customer_type,
            'sales_owner_name' => $sale->sales_owner_name_snapshot ?? $sale->salesOwner?->name,
            'gross_sale' => (string) $sale->net_total,
            'posted_return_value' => $this->fromCents($postedReturnCents),
            'net_sales' => $this->fromCents($netSalesCents),
            'refund_due' => $this->fromCents($postedReturnCents),
            'refund_paid' => $this->fromCents($refundPaidCents),
            'pending_refund' => $this->fromCents($pendingRefundCents),
            'finalized_at' => $sale->finalized_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingReturnKey(IdempotencyKey $existingKey, string $payloadHash): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return $this->error(
                'IDEMPOTENCY_CONFLICT',
                'Idempotency key sudah digunakan dengan data transaksi retur yang berbeda.',
                409
            );
        }

        $salesReturn = SalesReturn::query()
            ->with(['sale', 'salesOwner', 'creator', 'items', 'refund.recorder', 'inspections.items', 'inspections.inspector'])
            ->find((int) $existingKey->resource_id);

        if ($salesReturn === null) {
            return $this->error('RETURN_NOT_FOUND', 'Dokumen retur tidak ditemukan.', 404);
        }

        return [
            'sales_return' => $salesReturn,
            'idempotent_replay' => true,
        ];
    }

    /**
     * Exact integer half-up rounding for (totalCents * numerator / denominator) without float division.
     */
    private function roundHalfUpRatio(int $totalCents, int $numerator, int $denominator): int
    {
        if ($totalCents === 0 || $numerator === 0) {
            return 0;
        }

        return intdiv((2 * $totalCents * $numerator) + $denominator, 2 * $denominator);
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

    /**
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

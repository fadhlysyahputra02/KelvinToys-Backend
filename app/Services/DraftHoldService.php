<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\User;
use App\Support\BelowCostEvaluator;
use App\Support\InventoryBroadcaster;
use App\Support\ProductNameMatcher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class DraftHoldService
{
    public function __construct(
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * Set or update an absolute quantity on a draft order line and atomically acquire/update/release its temporary hold.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function setHoldLine(
        int $orderId,
        string $idempotencyKey,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $expectedVersion = (int) $data['version'];
        $productId = (int) $data['product_id'];
        $inputQuantity = (int) $data['input_quantity'];
        $inputUnit = (string) $data['input_unit'];
        $expectedPiecesPerBox = isset($data['expected_pieces_per_box']) ? (int) $data['expected_pieces_per_box'] : null;
        $expectedUnitPrice = isset($data['expected_unit_price']) && $data['expected_unit_price'] !== null
            ? ProductNameMatcher::formatDecimal($data['expected_unit_price'])
            : null;

        $payloadHash = hash('sha256', (string) json_encode([
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
            'product_id' => $productId,
            'input_quantity' => $inputQuantity,
            'input_unit' => $inputUnit,
            'expected_pieces_per_box' => $expectedPiecesPerBox,
            'expected_unit_price' => $expectedUnitPrice,
        ]));

        try {
            return DB::transaction(function () use (
                $orderId,
                $idempotencyKey,
                $payloadHash,
                $expectedVersion,
                $productId,
                $inputQuantity,
                $inputUnit,
                $expectedPiecesPerBox,
                $expectedUnitPrice,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_DRAFT_HOLD_LINE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingHoldLineKey($existingKey, $payloadHash, $productId);
                }

                $order = Order::query()->with('items')->lockForUpdate()->find($orderId);
                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if ($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) {
                    return $this->error('FORBIDDEN', 'Anda tidak memiliki akses ke pesanan ini.', 403);
                }

                if ($order->status !== Order::STATUS_DRAFT) {
                    return $this->error('INVALID_ORDER_STATUS', 'Hold hanya dapat diubah pada pesanan berstatus draft.', 422);
                }

                if ((int) $order->version !== $expectedVersion) {
                    $order->load(['owner', 'items.stockAllocations.stockLocation']);

                    return $this->error(
                        'VERSION_CONFLICT',
                        'Data draft telah berubah. Muat ulang data terbaru sebelum melanjutkan.',
                        409,
                        [
                            'current_version' => (int) $order->version,
                            'current_hold_revision' => (int) $order->hold_revision,
                            'current_order' => $order->toApiArray(includeItems: true),
                        ],
                    );
                }

                $product = Product::query()->lockForUpdate()->find($productId);
                if ($product === null) {
                    return $this->error('PRODUCT_NOT_FOUND', 'Barang tidak ditemukan atau sudah dihapus.', 404);
                }

                $now = now();
                $otherActiveHolds = (int) StockHold::query()
                    ->where('product_id', $product->id)
                    ->where('order_id', '!=', $order->id)
                    ->active()
                    ->lockForUpdate()
                    ->sum('held_pieces');

                $maxAvailablePieces = max(0, (int) $product->sellable_stock - (int) $product->reserved_stock - $otherActiveHolds);

                $existingItem = $order->items->firstWhere('product_id', $product->id);
                $existingHold = StockHold::query()
                    ->where('order_id', $order->id)
                    ->where('product_id', $product->id)
                    ->where('status', StockHold::STATUS_ACTIVE)
                    ->lockForUpdate()
                    ->first();

                // Quantity 0 -> remove line & release hold (allowed even if product became inactive)
                if ($inputQuantity === 0) {
                    $newHoldRevision = ((int) $order->hold_revision) + 1;

                    if ($existingHold !== null) {
                        $existingHold->status = $existingHold->expires_at->isPast()
                            ? StockHold::STATUS_EXPIRED
                            : StockHold::STATUS_RELEASED;
                        $existingHold->released_at = $now;
                        $existingHold->release_reason = 'line_removed';
                        $existingHold->save();
                        $this->stockLocations->releaseHoldAllocations(
                            [(int) $existingHold->id],
                            $existingHold->status === StockHold::STATUS_EXPIRED
                                ? OrderItemStockAllocation::STATUS_EXPIRED
                                : OrderItemStockAllocation::STATUS_RELEASED,
                        );
                    }

                    if ($existingItem !== null) {
                        $existingItem->delete();
                    }

                    $order->total_amount = $this->recalculateOrderTotal($order);
                    $order->version = ((int) $order->version) + 1;
                    $order->hold_revision = $newHoldRevision;
                    $order->save();

                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'hold_released',
                    );

                    IdempotencyKey::query()->create([
                        'actor_id' => $actor->id,
                        'operation' => IdempotencyKey::OP_DRAFT_HOLD_LINE,
                        'idempotency_key' => $idempotencyKey,
                        'payload_hash' => $payloadHash,
                        'resource_type' => 'order',
                        'resource_id' => $order->id,
                    ]);

                    $order->load(['owner', 'items.stockAllocations.stockLocation']);

                    return [
                        'order' => $order,
                        'hold' => null,
                        'max_available_pieces' => $maxAvailablePieces,
                        'server_time' => $now->toIso8601String(),
                        'idempotent_replay' => false,
                    ];
                }

                // inputQuantity > 0
                if (! $product->is_active) {
                    return $this->error('PRODUCT_INACTIVE', 'Barang berstatus nonaktif dan tidak dapat di-hold.', 422);
                }

                $maxItems = max(1, (int) config('orders.max_items', 100));
                if ($existingItem === null && $order->items->count() >= $maxItems) {
                    return $this->error('MAX_ORDER_ITEMS_EXCEEDED', "Maksimal {$maxItems} item per pesanan.", 422);
                }

                $piecesPerBox = (int) $product->pieces_per_box;
                $unitPrice = $inputUnit === OrderItem::UNIT_BOX
                    ? (string) $product->selling_price_box
                    : (string) $product->selling_price_piece;

                if (
                    ($expectedPiecesPerBox !== null && $expectedPiecesPerBox !== $piecesPerBox)
                    || ($expectedUnitPrice !== null && $expectedUnitPrice !== $unitPrice)
                ) {
                    return $this->error(
                        'ORDER_SNAPSHOT_CONFLICT',
                        'Harga jual atau isi dus master telah berubah. Muat ulang data barang sebelum melanjutkan.',
                        409,
                        [
                            'changes' => [[
                                'product_id' => $product->id,
                                'item_code' => $product->item_code,
                                'current_pieces_per_box' => $piecesPerBox,
                                'current_unit_price' => $unitPrice,
                            ]],
                        ],
                    );
                }

                $desiredPieces = $inputUnit === OrderItem::UNIT_BOX
                    ? $inputQuantity * $piecesPerBox
                    : $inputQuantity;

                if ($desiredPieces > $maxAvailablePieces) {
                    $order->load(['owner', 'items.stockAllocations.stockLocation']);
                    $acceptedHold = ($existingHold !== null && $existingHold->isCurrentlyActive())
                        ? $this->formatHold($existingHold)
                        : null;

                    return $this->error(
                        'INSUFFICIENT_AVAILABLE_STOCK',
                        "Stok tersedia untuk {$product->item_code} tidak mencukupi.",
                        422,
                        [
                            'product_id' => $product->id,
                            'item_code' => $product->item_code,
                            'requested_pieces' => $desiredPieces,
                            'max_available_pieces' => $maxAvailablePieces,
                            'accepted_order' => $order->toApiArray(includeItems: true),
                            'accepted_hold' => $acceptedHold,
                            'server_time' => $now->toIso8601String(),
                        ],
                    );
                }

                // Alokasi lokasi hold (store dulu, lalu gudang luar);
                // hold lama pesanan ini tidak mengurangi ketersediaan.
                $allocationPlan = $this->stockLocations->planAllocation(
                    $product,
                    $desiredPieces,
                    excludeOrderId: (int) $order->id,
                );
                if ($allocationPlan === null) {
                    return $this->error(
                        'INSUFFICIENT_AVAILABLE_STOCK',
                        "Stok tersedia di lokasi aktif untuk {$product->item_code} tidak mencukupi.",
                        422,
                        [
                            'product_id' => $product->id,
                            'item_code' => $product->item_code,
                            'requested_pieces' => $desiredPieces,
                            'max_available_pieces' => $maxAvailablePieces,
                            'server_time' => $now->toIso8601String(),
                        ],
                    );
                }

                $lineTotal = BelowCostEvaluator::multiplyDecimal($unitPrice, $inputQuantity);
                $lineData = [
                    'product_id' => $product->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'input_quantity' => $inputQuantity,
                    'input_unit' => $inputUnit,
                    'snapshot_pieces_per_box' => $piecesPerBox,
                    'total_pieces' => $desiredPieces,
                    'unit_price_snapshot' => $unitPrice,
                    'line_total' => $lineTotal,
                ];

                if ($existingItem !== null) {
                    $existingItem->update($lineData);
                    $orderItem = $existingItem->refresh();
                } else {
                    $orderItem = $order->items()->create($lineData);
                }

                $newHoldRevision = ((int) $order->hold_revision) + 1;
                $ttlSeconds = max(30, (int) config('orders.hold_ttl_seconds', 180));
                $expiresAt = $now->copy()->addSeconds($ttlSeconds);

                if ($existingHold !== null) {
                    $existingHold->status = StockHold::STATUS_RELEASED;
                    $existingHold->released_at = $now;
                    $existingHold->release_reason = 'replaced_by_line_update';
                    $existingHold->save();
                    $this->stockLocations->releaseHoldAllocations([(int) $existingHold->id]);
                }

                $newHold = StockHold::query()->create([
                    'order_id' => $order->id,
                    'order_item_id' => $orderItem->id,
                    'product_id' => $product->id,
                    'owner_id' => $order->owner_id,
                    'held_pieces' => $desiredPieces,
                    'status' => StockHold::STATUS_ACTIVE,
                    'hold_revision' => $newHoldRevision,
                    'expires_at' => $expiresAt,
                ]);

                $this->stockLocations->createAllocations(
                    $order,
                    $orderItem,
                    $newHold,
                    $product,
                    $allocationPlan,
                    OrderItemStockAllocation::STATUS_HELD,
                );

                $order->total_amount = $this->recalculateOrderTotal($order);
                $order->version = ((int) $order->version) + 1;
                $order->hold_revision = $newHoldRevision;
                $order->save();

                $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                $product->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.hold_line_updated',
                    'changes' => [
                        'product_id' => $product->id,
                        'held_pieces' => $desiredPieces,
                        'hold_revision' => $newHoldRevision,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'hold_updated',
                );

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_DRAFT_HOLD_LINE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);

                return [
                    'order' => $order,
                    'hold' => $this->formatHold($newHold),
                    'max_available_pieces' => $maxAvailablePieces,
                    'server_time' => $now->toIso8601String(),
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_DRAFT_HOLD_LINE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingHoldLineKey($existingKey, $payloadHash, $productId);
                }
            }

            throw $e;
        }
    }

    /**
     * Extend active non-expired holds for a draft without incrementing order version/hold_revision.
     *
     * @return array<string, mixed>
     */
    public function heartbeat(int $orderId, User $actor): array
    {
        return DB::transaction(function () use ($orderId, $actor): array {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if ($order === null) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }

            if ($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) {
                return $this->error('FORBIDDEN', 'Anda tidak memiliki akses ke pesanan ini.', 403);
            }

            if ($order->status !== Order::STATUS_DRAFT) {
                return $this->error('INVALID_ORDER_STATUS', 'Heartbeat hanya berlaku untuk pesanan berstatus draft.', 422);
            }

            $now = now();
            $activeHolds = StockHold::query()
                ->where('order_id', $order->id)
                ->active()
                ->lockForUpdate()
                ->get();

            if ($activeHolds->isEmpty()) {
                return $this->error(
                    'HOLD_EXPIRED',
                    'Hold sementara sudah kedaluwarsa atau tidak ada. Lakukan reacquire untuk mengambil ulang hold.',
                    409,
                    ['server_time' => $now->toIso8601String()],
                );
            }

            $ttlSeconds = max(30, (int) config('orders.hold_ttl_seconds', 180));
            $newExpiresAt = $now->copy()->addSeconds($ttlSeconds);

            foreach ($activeHolds as $hold) {
                $hold->expires_at = $newExpiresAt;
                $hold->save();
            }

            return [
                'order_id' => $order->id,
                'active_holds_count' => $activeHolds->count(),
                'expires_at' => $newExpiresAt->toIso8601String(),
                'server_time' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Release all active holds of a draft without deleting the draft.
     *
     * @return array<string, mixed>
     */
    public function releaseHolds(int $orderId, ?int $expectedHoldRevision, User $actor): array
    {
        return DB::transaction(function () use ($orderId, $expectedHoldRevision, $actor): array {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if ($order === null) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }

            if ($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) {
                return $this->error('FORBIDDEN', 'Anda tidak memiliki akses ke pesanan ini.', 403);
            }

            if ($order->status !== Order::STATUS_DRAFT) {
                return $this->error(
                    'INVALID_ORDER_STATUS',
                    'Hanya hold pada draft yang dapat dilepas melalui endpoint ini.',
                    422,
                );
            }

            if ($expectedHoldRevision !== null && $expectedHoldRevision < (int) $order->hold_revision) {
                return $this->error(
                    'HOLD_REVISION_CONFLICT',
                    'Permintaan release berasal dari revisi hold lama dan diabaikan.',
                    409,
                    ['current_hold_revision' => (int) $order->hold_revision],
                );
            }

            $now = now();
            $holds = StockHold::query()
                ->where('order_id', $order->id)
                ->where('status', StockHold::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get();

            $releasedCount = 0;
            $productIds = $holds->pluck('product_id')->unique()->sort()->values()->all();

            if ($holds->isNotEmpty()) {
                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($holds as $hold) {
                    $hold->status = $hold->expires_at->isPast()
                        ? StockHold::STATUS_EXPIRED
                        : StockHold::STATUS_RELEASED;
                    $hold->released_at = $now;
                    $hold->release_reason = 'manual_release';
                    $hold->save();
                    $this->stockLocations->releaseHoldAllocations(
                        [(int) $hold->id],
                        $hold->status === StockHold::STATUS_EXPIRED
                            ? OrderItemStockAllocation::STATUS_EXPIRED
                            : OrderItemStockAllocation::STATUS_RELEASED,
                        $actor,
                        'Hold pesanan '.$order->order_number.' dilepas manual.',
                    );
                    $releasedCount++;
                }

                $order->hold_revision = ((int) $order->hold_revision) + 1;
                $order->save();

                foreach ($products as $product) {
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'hold_released',
                    );
                }
            }

            $order->load(['owner', 'items.stockAllocations.stockLocation']);

            return [
                'order' => $order,
                'released_count' => $releasedCount,
                'server_time' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Explicitly re-acquire temporary holds for all items of an existing draft after expiry.
     *
     * @return array<string, mixed>
     */
    public function reacquireHolds(
        int $orderId,
        string $idempotencyKey,
        int $expectedVersion,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $payloadHash = hash('sha256', (string) json_encode([
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
        ]));

        try {
            return DB::transaction(function () use (
                $orderId,
                $idempotencyKey,
                $payloadHash,
                $expectedVersion,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_DRAFT_HOLD_REACQUIRE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReacquireKey($existingKey, $payloadHash);
                }

                $order = Order::query()->with('items')->lockForUpdate()->find($orderId);
                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if ($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) {
                    return $this->error('FORBIDDEN', 'Anda tidak memiliki akses ke pesanan ini.', 403);
                }

                if ($order->status !== Order::STATUS_DRAFT) {
                    return $this->error('INVALID_ORDER_STATUS', 'Hanya draft yang dapat melakukan reacquire hold.', 422);
                }

                if ((int) $order->version !== $expectedVersion) {
                    $order->load(['owner', 'items.stockAllocations.stockLocation']);

                    return $this->error(
                        'VERSION_CONFLICT',
                        'Data draft telah berubah. Muat ulang data terbaru sebelum melanjutkan.',
                        409,
                        [
                            'current_version' => (int) $order->version,
                            'current_order' => $order->toApiArray(includeItems: true),
                        ],
                    );
                }

                if ($order->items->isEmpty()) {
                    return $this->error('EMPTY_ORDER_ITEMS', 'Draft tidak memiliki item untuk di-hold.', 422);
                }

                $productIds = $order->items->pluck('product_id')->unique()->sort()->values()->all();
                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $now = now();
                $snapshotChanges = [];

                foreach ($order->items as $item) {
                    /** @var Product|null $product */
                    $product = $products->get($item->product_id);
                    if ($product === null || ! $product->is_active) {
                        return $this->error(
                            'PRODUCT_INACTIVE',
                            "Barang {$item->item_code_snapshot} tidak aktif atau sudah dihapus.",
                            422,
                            ['product_id' => $item->product_id],
                        );
                    }

                    $currentUnitPrice = $item->input_unit === OrderItem::UNIT_BOX
                        ? (string) $product->selling_price_box
                        : (string) $product->selling_price_piece;

                    if (
                        (int) $item->snapshot_pieces_per_box !== (int) $product->pieces_per_box
                        || (string) $item->unit_price_snapshot !== $currentUnitPrice
                    ) {
                        $snapshotChanges[] = [
                            'product_id' => $product->id,
                            'item_code' => $product->item_code,
                            'current_pieces_per_box' => (int) $product->pieces_per_box,
                            'current_unit_price' => $currentUnitPrice,
                        ];
                    }
                }

                if ($snapshotChanges !== []) {
                    return $this->error(
                        'ORDER_SNAPSHOT_CONFLICT',
                        'Harga jual atau isi dus master telah berubah. Perbarui draft sebelum reacquire hold.',
                        409,
                        ['changes' => $snapshotChanges],
                    );
                }

                foreach ($order->items as $item) {
                    /** @var Product $product */
                    $product = $products->get($item->product_id);
                    $otherActiveHolds = (int) StockHold::query()
                        ->where('product_id', $product->id)
                        ->where('order_id', '!=', $order->id)
                        ->active()
                        ->lockForUpdate()
                        ->sum('held_pieces');

                    $available = (int) $product->sellable_stock - (int) $product->reserved_stock - $otherActiveHolds;
                    if ($available < (int) $item->total_pieces) {
                        return $this->error(
                            'INSUFFICIENT_AVAILABLE_STOCK',
                            "Stok tersedia untuk {$product->item_code} tidak mencukupi.",
                            422,
                            [
                                'product_id' => $product->id,
                                'item_code' => $product->item_code,
                                'available_stock' => max(0, $available),
                                'requested_pieces' => (int) $item->total_pieces,
                            ],
                        );
                    }
                }

                // Rencana alokasi lokasi semua item dulu (hold lama
                // pesanan ini tidak mengurangi ketersediaan).
                $allocationPlans = [];
                foreach ($order->items as $item) {
                    /** @var Product $product */
                    $product = $products->get($item->product_id);
                    $plan = $this->stockLocations->planAllocation(
                        $product,
                        (int) $item->total_pieces,
                        excludeOrderId: (int) $order->id,
                    );
                    if ($plan === null) {
                        return $this->error(
                            'INSUFFICIENT_AVAILABLE_STOCK',
                            "Stok tersedia di lokasi aktif untuk {$product->item_code} tidak mencukupi.",
                            422,
                            [
                                'product_id' => $product->id,
                                'item_code' => $product->item_code,
                                'requested_pieces' => (int) $item->total_pieces,
                            ],
                        );
                    }
                    $allocationPlans[(int) $item->id] = $plan;
                }

                $this->stockLocations->releaseOrderHoldAllocations((int) $order->id);

                // Release/expire any previous active holds of this order and create fresh ones
                StockHold::query()
                    ->where('order_id', $order->id)
                    ->where('status', StockHold::STATUS_ACTIVE)
                    ->update([
                        'status' => StockHold::STATUS_RELEASED,
                        'released_at' => $now,
                        'release_reason' => 'reacquired',
                    ]);

                $newHoldRevision = ((int) $order->hold_revision) + 1;
                $ttlSeconds = max(30, (int) config('orders.hold_ttl_seconds', 180));
                $expiresAt = $now->copy()->addSeconds($ttlSeconds);
                $createdHolds = [];

                foreach ($order->items as $item) {
                    $hold = StockHold::query()->create([
                        'order_id' => $order->id,
                        'order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'owner_id' => $order->owner_id,
                        'held_pieces' => (int) $item->total_pieces,
                        'status' => StockHold::STATUS_ACTIVE,
                        'hold_revision' => $newHoldRevision,
                        'expires_at' => $expiresAt,
                    ]);
                    /** @var Product $product */
                    $product = $products->get($item->product_id);
                    $this->stockLocations->createAllocations(
                        $order,
                        $item,
                        $hold,
                        $product,
                        $allocationPlans[(int) $item->id],
                        OrderItemStockAllocation::STATUS_HELD,
                    );
                    $createdHolds[] = $this->formatHold($hold);
                }

                $order->version = ((int) $order->version) + 1;
                $order->hold_revision = $newHoldRevision;
                $order->save();

                foreach ($products as $product) {
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'hold_acquired',
                    );
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.hold_reacquired',
                    'changes' => [
                        'hold_revision' => $newHoldRevision,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_DRAFT_HOLD_REACQUIRE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);

                return [
                    'order' => $order,
                    'holds' => $createdHolds,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'server_time' => $now->toIso8601String(),
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_DRAFT_HOLD_REACQUIRE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingReacquireKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    private function recalculateOrderTotal(Order $order): string
    {
        $total = BigDecimal::zero();
        foreach ($order->items()->get() as $item) {
            $total = $total->plus((string) $item->line_total);
        }

        return $total->toScale(2, RoundingMode::HalfUp)->__toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingHoldLineKey(IdempotencyKey $existingKey, string $payloadHash, int $productId): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return $this->error('IDEMPOTENCY_CONFLICT', 'Idempotency key sudah digunakan dengan payload yang berbeda.', 409);
        }

        $order = Order::query()->with(['owner', 'items.stockAllocations.stockLocation'])->findOrFail($existingKey->resource_id);
        $currentHold = StockHold::query()
            ->where('order_id', $order->id)
            ->where('product_id', $productId)
            ->where('status', StockHold::STATUS_ACTIVE)
            ->first();

        return [
            'order' => $order,
            'hold' => ($currentHold !== null && $currentHold->isCurrentlyActive()) ? $this->formatHold($currentHold) : null,
            'server_time' => now()->toIso8601String(),
            'idempotent_replay' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingReacquireKey(IdempotencyKey $existingKey, string $payloadHash): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return $this->error('IDEMPOTENCY_CONFLICT', 'Idempotency key sudah digunakan dengan payload yang berbeda.', 409);
        }

        $order = Order::query()->with(['owner', 'items.stockAllocations.stockLocation'])->findOrFail($existingKey->resource_id);
        $activeHolds = StockHold::query()
            ->where('order_id', $order->id)
            ->active()
            ->get()
            ->map(fn (StockHold $h): array => $this->formatHold($h))
            ->all();

        return [
            'order' => $order,
            'holds' => $activeHolds,
            'expires_at' => $activeHolds[0]['expires_at'] ?? null,
            'server_time' => now()->toIso8601String(),
            'idempotent_replay' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatHold(StockHold $hold): array
    {
        return [
            'id' => $hold->id,
            'product_id' => (int) $hold->product_id,
            'held_pieces' => (int) $hold->held_pieces,
            'status' => $hold->status,
            'hold_revision' => (int) $hold->hold_revision,
            'expires_at' => $hold->expires_at?->toIso8601String(),
            'allocations' => OrderItemStockAllocation::withoutGlobalScopes()
                ->where('stock_hold_id', $hold->id)
                ->where('status', OrderItemStockAllocation::STATUS_HELD)
                ->with('stockLocation')
                ->orderBy('id')
                ->get()
                ->map(fn (OrderItemStockAllocation $a): array => $a->toApiArray())
                ->all(),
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

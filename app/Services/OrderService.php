<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\BelowCostEvaluator;
use App\Support\InventoryBroadcaster;
use App\Support\ProductNameMatcher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private readonly AppNotificationService $notifications,
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * Create a draft order (does not reserve stock).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createDraft(
        string $idempotencyKey,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = $this->normalizeInputItems($data['items'] ?? []);
        $payloadHash = hash('sha256', (string) json_encode([
            'customer_id' => $data['customer_id'] ?? null,
            'customer_name' => isset($data['customer_name']) ? Customer::normalizeDisplayName((string) $data['customer_name']) : null,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            'items' => $normalizedItems,
        ]));

        try {
            return DB::transaction(function () use (
                $idempotencyKey,
                $payloadHash,
                $data,
                $normalizedItems,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }

                $customerResolved = $this->resolveCustomer($data, requireCustomer: false);
                if (isset($customerResolved['error'])) {
                    return $customerResolved;
                }

                $productIds = array_column($normalizedItems, 'product_id');
                if (count($productIds) !== count(array_unique($productIds))) {
                    return $this->error(
                        'DUPLICATE_ORDER_PRODUCT',
                        'Produk yang sama tidak boleh muncul lebih dari satu kali dalam satu pesanan.',
                        422,
                    );
                }

                $sortedIds = $productIds;
                sort($sortedIds);
                $products = Product::query()
                    ->whereIn('id', $sortedIds)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');

                $built = $this->buildItemsFromMaster($normalizedItems, $products);
                if (isset($built['error'])) {
                    return $built;
                }

                $now = now();
                $order = Order::query()->create([
                    'order_number' => 'ORD-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'status' => Order::STATUS_DRAFT,
                    'owner_id' => $actor->id,
                    'customer_id' => $customerResolved['customer_id'],
                    'customer_type' => $customerResolved['customer_type'],
                    'customer_name_snapshot' => $customerResolved['customer_name_snapshot'],
                    'total_amount' => $built['total_amount'],
                    'notes' => isset($data['notes']) && $data['notes'] !== null ? trim((string) $data['notes']) : null,
                    'version' => 1,
                ]);

                foreach ($built['lines'] as $line) {
                    $order->items()->create($line);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.draft_created',
                    'changes' => [
                        'order_number' => $order->order_number,
                        'owner_id' => $order->owner_id,
                        'customer_type' => $order->customer_type,
                        'customer_name_snapshot' => $order->customer_name_snapshot,
                        'total_amount' => (string) $order->total_amount,
                        'item_count' => count($built['lines']),
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_ORDER_CREATE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);

                return [
                    'order' => $order,
                    'idempotent_replay' => false,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Update an existing draft order (does not reserve stock).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateDraft(
        int $orderId,
        int $expectedVersion,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = $this->normalizeInputItems($data['items'] ?? []);
        $productIds = array_column($normalizedItems, 'product_id');
        if (count($productIds) !== count(array_unique($productIds))) {
            return $this->error(
                'DUPLICATE_ORDER_PRODUCT',
                'Produk yang sama tidak boleh muncul lebih dari satu kali dalam satu pesanan.',
                422,
            );
        }

        return DB::transaction(function () use (
            $orderId,
            $expectedVersion,
            $data,
            $normalizedItems,
            $productIds,
            $actor,
            $ipAddress,
            $userAgent,
        ): array {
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
                    'Hanya pesanan berstatus draft yang dapat diubah melalui endpoint ini.',
                    422,
                );
            }

            if ((int) $order->version !== $expectedVersion) {
                return $this->versionConflict($order);
            }

            $customerResolved = $this->resolveCustomer($data, requireCustomer: false);
            if (isset($customerResolved['error'])) {
                return $customerResolved;
            }

            $sortedIds = $productIds;
            sort($sortedIds);
            $products = Product::query()
                ->whereIn('id', $sortedIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

            $built = $this->buildItemsFromMaster($normalizedItems, $products);
            if (isset($built['error'])) {
                return $built;
            }

            $order->customer_id = $customerResolved['customer_id'];
            $order->customer_type = $customerResolved['customer_type'];
            $order->customer_name_snapshot = $customerResolved['customer_name_snapshot'];
            $order->total_amount = $built['total_amount'];
            $order->notes = array_key_exists('notes', $data)
                ? ($data['notes'] !== null ? trim((string) $data['notes']) : null)
                : $order->notes;
            $order->version = ((int) $order->version) + 1;
            $order->save();

            $order->items()->delete();
            foreach ($built['lines'] as $line) {
                $order->items()->create($line);
            }

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_type' => 'order',
                'entity_id' => $order->id,
                'action' => 'order.draft_updated',
                'changes' => [
                    'order_number' => $order->order_number,
                    'customer_type' => $order->customer_type,
                    'customer_name_snapshot' => $order->customer_name_snapshot,
                    'total_amount' => (string) $order->total_amount,
                    'item_count' => count($built['lines']),
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $order->load(['owner', 'items.stockAllocations.stockLocation']);

            return [
                'order' => $order,
            ];
        });
    }

    /**
     * Confirm a draft order and atomically reserve stock.
     *
     * @return array<string, mixed>
     */
    public function confirm(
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
                    ->where('operation', IdempotencyKey::OP_ORDER_CONFIRM)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }

                $order = Order::query()->with('items')->lockForUpdate()->find($orderId);
                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if ($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) {
                    return $this->error('FORBIDDEN', 'Anda tidak memiliki akses ke pesanan ini.', 403);
                }

                if ($order->status !== Order::STATUS_DRAFT) {
                    return $this->error(
                        'INVALID_ORDER_STATUS',
                        'Hanya pesanan berstatus draft yang dapat dikonfirmasi.',
                        422,
                    );
                }

                if ((int) $order->version !== $expectedVersion) {
                    return $this->versionConflict($order);
                }

                if ($order->items->isEmpty()) {
                    return $this->error('EMPTY_ORDER_ITEMS', 'Pesanan harus memiliki minimal 1 item.', 422);
                }

                // Validate customer requirement on confirmation
                if ($order->customer_type === Order::CUSTOMER_TYPE_MASTER) {
                    $customer = $order->customer_id !== null
                        ? Customer::query()->find($order->customer_id)
                        : null;
                    if ($customer === null || ! $customer->is_active) {
                        return $this->error(
                            'CUSTOMER_INACTIVE',
                            'Customer langganan tidak aktif atau tidak ditemukan.',
                            422,
                        );
                    }
                    $order->customer_name_snapshot = $customer->name;
                } elseif (trim((string) $order->customer_name_snapshot) === '') {
                    return $this->error(
                        'CUSTOMER_REQUIRED',
                        'Customer langganan atau nama customer manual wajib diisi sebelum konfirmasi.',
                        422,
                    );
                }

                $productIds = $order->items->pluck('product_id')->unique()->sort()->values()->all();
                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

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
                            'name' => $product->name,
                            'input_unit' => $item->input_unit,
                            'old_pieces_per_box' => (int) $item->snapshot_pieces_per_box,
                            'current_pieces_per_box' => (int) $product->pieces_per_box,
                            'old_unit_price' => (string) $item->unit_price_snapshot,
                            'current_unit_price' => $currentUnitPrice,
                        ];
                    }
                }

                if ($snapshotChanges !== []) {
                    return $this->error(
                        'ORDER_SNAPSHOT_CONFLICT',
                        'Harga jual atau isi dus master telah berubah sejak draft dibuat. Perbarui draft sebelum konfirmasi.',
                        409,
                        ['changes' => $snapshotChanges],
                    );
                }

                // Check if this draft used temporary holds (any StockHold row exists for this order)
                $hasHoldRecords = StockHold::query()->where('order_id', $order->id)->exists();
                $activeHoldsByProduct = StockHold::query()
                    ->where('order_id', $order->id)
                    ->active()
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

                if ($hasHoldRecords) {
                    $expiredProductIds = [];
                    foreach ($order->items as $item) {
                        /** @var StockHold|null $hold */
                        $hold = $activeHoldsByProduct->get($item->product_id);
                        if ($hold === null || (int) $hold->held_pieces !== (int) $item->total_pieces) {
                            $expiredProductIds[] = (int) $item->product_id;
                        }
                    }

                    if ($expiredProductIds !== []) {
                        return $this->error(
                            'HOLD_EXPIRED',
                            'Hold sementara untuk satu atau lebih item telah kedaluwarsa atau dilepas. Lakukan reacquire hold sebelum konfirmasi.',
                            409,
                            [
                                'expired_product_ids' => $expiredProductIds,
                                'server_time' => now()->toIso8601String(),
                            ],
                        );
                    }
                }

                // Check available stock for all items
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
                                'sellable_stock' => (int) $product->sellable_stock,
                                'reserved_stock' => (int) $product->reserved_stock,
                                'temp_reserved_stock' => $otherActiveHolds,
                                'available_stock' => max(0, $available),
                                'requested_pieces' => (int) $item->total_pieces,
                            ],
                        );
                    }
                }

                // Rencana alokasi lokasi untuk semua item dihitung
                // penuh dulu (store dulu, lalu gudang luar urut dibuat)
                // sebelum ada mutasi, agar kegagalan satu item tidak
                // meninggalkan reservasi parsial. Pesanan ber-hold
                // mengonversi alokasi held-nya (lokasi asal hold).
                $allocationPlans = [];
                if (! $hasHoldRecords) {
                    foreach ($order->items as $item) {
                        /** @var Product $product */
                        $product = $products->get($item->product_id);
                        $plan = $this->stockLocations->planAllocation($product, (int) $item->total_pieces);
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
                }

                $now = now();
                foreach ($order->items as $item) {
                    /** @var Product $product */
                    $product = $products->get($item->product_id);
                    $product->reserved_stock = ((int) $product->reserved_stock) + (int) $item->total_pieces;
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    /** @var StockHold|null $hold */
                    $hold = $activeHoldsByProduct->get($item->product_id);
                    if ($hold !== null) {
                        $hold->status = StockHold::STATUS_CONVERTED;
                        $hold->released_at = $now;
                        $hold->release_reason = 'converted_to_reservation';
                        $hold->save();
                    }

                    StockReservation::query()->create([
                        'order_id' => $order->id,
                        'order_item_id' => $item->id,
                        'product_id' => $product->id,
                        'owner_id' => $order->owner_id,
                        'reserved_pieces' => (int) $item->total_pieces,
                        'status' => StockReservation::STATUS_ACTIVE,
                    ]);

                    if ($hasHoldRecords) {
                        $converted = $this->stockLocations->convertHoldsToReserved($order, $item, $product);
                        if ($converted === null) {
                            // Sudah divalidasi jumlah hold-nya di atas;
                            // ini pengaman invarian alokasi lokasi.
                            throw new \RuntimeException('Alokasi hold tidak cocok dengan qty item saat konfirmasi.');
                        }
                    } else {
                        $this->stockLocations->createAllocations(
                            $order,
                            $item,
                            null,
                            $product,
                            $allocationPlans[(int) $item->id],
                            OrderItemStockAllocation::STATUS_RESERVED,
                        );
                    }

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'order_confirmed',
                    );
                }

                $order->status = Order::STATUS_CONFIRMED;
                $order->confirmed_at = $now;
                $order->confirmed_by = $actor->id;
                $order->version = ((int) $order->version) + 1;
                $order->hold_revision = ((int) $order->hold_revision) + 1;
                $order->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.confirmed',
                    'changes' => [
                        'order_number' => $order->order_number,
                        'owner_id' => $order->owner_id,
                        'reserved_items' => $order->items->map(fn (OrderItem $i): array => [
                            'product_id' => $i->product_id,
                            'reserved_pieces' => (int) $i->total_pieces,
                        ])->all(),
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_ORDER_CONFIRM,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);
                $this->notifyOrderConfirmed($order, $actor);

                return [
                    'order' => $order,
                    'idempotent_replay' => false,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_CONFIRM)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Admin revises a confirmed order, adjusting reservations atomically by delta without double-counting own booking.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function reviseConfirmed(
        int $orderId,
        string $idempotencyKey,
        int $expectedVersion,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = $this->normalizeInputItems($data['items'] ?? []);
        $reason = trim((string) $data['reason']);
        $payloadHash = hash('sha256', (string) json_encode([
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
            'reason' => $reason,
            'customer_id' => $data['customer_id'] ?? null,
            'customer_name' => isset($data['customer_name']) ? Customer::normalizeDisplayName((string) $data['customer_name']) : null,
            'notes' => $data['notes'] ?? null,
            'items' => $normalizedItems,
        ]));

        try {
            return DB::transaction(function () use (
                $orderId,
                $idempotencyKey,
                $payloadHash,
                $expectedVersion,
                $data,
                $normalizedItems,
                $reason,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_REVISE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }

                $order = Order::query()->with(['items', 'reservations'])->lockForUpdate()->find($orderId);
                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if ($order->status !== Order::STATUS_CONFIRMED) {
                    return $this->error(
                        'INVALID_ORDER_STATUS',
                        'Hanya pesanan berstatus confirmed yang dapat direvisi melalui endpoint ini.',
                        422,
                    );
                }

                if ((int) $order->version !== $expectedVersion) {
                    return $this->versionConflict($order);
                }

                $newProductIds = array_column($normalizedItems, 'product_id');
                if (count($newProductIds) !== count(array_unique($newProductIds))) {
                    return $this->error(
                        'DUPLICATE_ORDER_PRODUCT',
                        'Produk yang sama tidak boleh muncul lebih dari satu kali dalam satu pesanan.',
                        422,
                    );
                }

                // Resolve customer if provided, otherwise keep existing snapshot
                $customerUpdated = array_key_exists('customer_id', $data) || array_key_exists('customer_name', $data);
                if ($customerUpdated) {
                    $customerResolved = $this->resolveCustomer($data, requireCustomer: true);
                    if (isset($customerResolved['error'])) {
                        return $customerResolved;
                    }
                    $order->customer_id = $customerResolved['customer_id'];
                    $order->customer_type = $customerResolved['customer_type'];
                    $order->customer_name_snapshot = $customerResolved['customer_name_snapshot'];
                }

                $oldItemsByProduct = $order->items->keyBy('product_id');
                $activeReservationsByProduct = $order->reservations
                    ->where('status', StockReservation::STATUS_ACTIVE)
                    ->groupBy('product_id')
                    ->map(fn (Collection $group): int => (int) $group->sum('reserved_pieces'));

                $unionProductIds = collect(array_merge(
                    $oldItemsByProduct->keys()->all(),
                    $newProductIds,
                ))->unique()->sort()->values()->all();

                $products = Product::query()
                    ->whereIn('id', $unionProductIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $newLines = [];
                $orderTotal = BigDecimal::zero();
                $newReservedByProduct = [];

                foreach ($normalizedItems as $input) {
                    $pid = $input['product_id'];
                    /** @var OrderItem|null $oldItem */
                    $oldItem = $oldItemsByProduct->get($pid);
                    /** @var Product|null $product */
                    $product = $products->get($pid);

                    if ($oldItem !== null && $oldItem->input_unit === $input['input_unit']) {
                        // Preserve existing snapshot (unit price & conversion) for unchanged product + unit
                        $piecesPerBox = (int) $oldItem->snapshot_pieces_per_box;
                        $unitPrice = (string) $oldItem->unit_price_snapshot;
                        $itemCodeSnapshot = $oldItem->item_code_snapshot;
                        $productNameSnapshot = $oldItem->product_name_snapshot;
                    } else {
                        // New product or changed unit -> must be active & take current master price/conversion
                        if ($product === null || ! $product->is_active) {
                            return $this->error(
                                'PRODUCT_INACTIVE',
                                'Barang baru/yang diubah satuannya tidak aktif atau sudah dihapus.',
                                422,
                                ['product_id' => $pid],
                            );
                        }

                        $piecesPerBox = (int) $product->pieces_per_box;
                        $unitPrice = $input['input_unit'] === OrderItem::UNIT_BOX
                            ? (string) $product->selling_price_box
                            : (string) $product->selling_price_piece;
                        $itemCodeSnapshot = $product->item_code;
                        $productNameSnapshot = $product->name;

                        if (
                            ($input['expected_pieces_per_box'] !== null && $input['expected_pieces_per_box'] !== $piecesPerBox)
                            || ($input['expected_unit_price'] !== null && $input['expected_unit_price'] !== $unitPrice)
                        ) {
                            return $this->error(
                                'ORDER_SNAPSHOT_CONFLICT',
                                'Harga jual atau isi dus master berubah sejak preview revisi. Muat ulang preview sebelum menyimpan.',
                                409,
                                [
                                    'changes' => [[
                                        'product_id' => $pid,
                                        'item_code' => $itemCodeSnapshot,
                                        'current_pieces_per_box' => $piecesPerBox,
                                        'current_unit_price' => $unitPrice,
                                    ]],
                                ],
                            );
                        }
                    }

                    $totalPieces = $input['input_unit'] === OrderItem::UNIT_BOX
                        ? $input['input_quantity'] * $piecesPerBox
                        : $input['input_quantity'];
                    $lineTotal = BelowCostEvaluator::multiplyDecimal($unitPrice, $input['input_quantity']);
                    $orderTotal = $orderTotal->plus($lineTotal);

                    $newLines[] = [
                        'product_id' => $pid,
                        'item_code_snapshot' => $itemCodeSnapshot,
                        'product_name_snapshot' => $productNameSnapshot,
                        'input_quantity' => $input['input_quantity'],
                        'input_unit' => $input['input_unit'],
                        'snapshot_pieces_per_box' => $piecesPerBox,
                        'total_pieces' => $totalPieces,
                        'unit_price_snapshot' => $unitPrice,
                        'line_total' => $lineTotal,
                    ];

                    $newReservedByProduct[$pid] = $totalPieces;
                }

                // Verify availability without double-counting this order's own existing reservations
                foreach ($unionProductIds as $pid) {
                    $oldReserved = (int) ($activeReservationsByProduct->get($pid) ?? 0);
                    $newReserved = (int) ($newReservedByProduct[$pid] ?? 0);

                    if ($newReserved > $oldReserved) {
                        /** @var Product|null $product */
                        $product = $products->get($pid);
                        $activeHolds = $product
                            ? (int) StockHold::query()->where('product_id', $product->id)->active()->lockForUpdate()->sum('held_pieces')
                            : 0;
                        $availableExcludingSelf = ($product ? ((int) $product->sellable_stock - (int) $product->reserved_stock - $activeHolds) : 0) + $oldReserved;

                        if ($newReserved > $availableExcludingSelf) {
                            return $this->error(
                                'INSUFFICIENT_AVAILABLE_STOCK',
                                'Stok tersedia tidak mencukupi untuk penambahan jumlah pesanan.',
                                422,
                                [
                                    'product_id' => $pid,
                                    'available_including_own_booking' => $availableExcludingSelf,
                                    'requested_pieces' => $newReserved,
                                ],
                            );
                        }
                    }
                }

                // Rencana alokasi lokasi baris baru dihitung sebelum
                // reservasi lama dilepas; booking pesanan ini sendiri
                // tidak mengurangi ketersediaan (excludeOrderId).
                $allocationPlans = [];
                foreach ($newLines as $line) {
                    /** @var Product|null $product */
                    $product = $products->get($line['product_id']);
                    if ($product === null) {
                        return $this->error('PRODUCT_INACTIVE', 'Barang tidak ditemukan atau sudah dihapus.', 422, [
                            'product_id' => $line['product_id'],
                        ]);
                    }
                    $plan = $this->stockLocations->planAllocation(
                        $product,
                        (int) $line['total_pieces'],
                        excludeOrderId: (int) $order->id,
                    );
                    if ($plan === null) {
                        return $this->error(
                            'INSUFFICIENT_AVAILABLE_STOCK',
                            'Stok tersedia di lokasi aktif tidak mencukupi untuk revisi pesanan.',
                            422,
                            [
                                'product_id' => $line['product_id'],
                                'requested_pieces' => (int) $line['total_pieces'],
                            ],
                        );
                    }
                    $allocationPlans[(int) $line['product_id']] = $plan;
                }

                $now = now();

                // Alokasi lokasi lama dilepas ke lokasi asalnya:
                // bagian belum terkurangi checklist hanya melepas
                // reservasi (stok fisik utuh), bagian yang sudah
                // terkurangi di-restock ke lokasi asal + log. Lalu
                // reservasi lama dilepas dan delta agregat diterapkan
                // hanya terhadap bagian yang masih ter-reservasi.
                $releaseSummary = $this->stockLocations->releaseOrderReservedAllocations(
                    (int) $order->id,
                    $actor,
                    StockMovement::TYPE_REVISION_RESTOCK,
                    'Revisi pesanan '.$order->order_number.': '.$reason,
                );

                // Produk dimuat ulang terkunci: pelepasan di atas bisa
                // menaikkan sellable_stock (restock bagian terkurangi)
                // dan instance lama tidak boleh menimpanya kembali.
                $products = Product::query()
                    ->whereIn('id', $unionProductIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                // Release all existing active reservations for this order and apply delta to products
                foreach ($order->reservations->where('status', StockReservation::STATUS_ACTIVE) as $res) {
                    $res->status = StockReservation::STATUS_RELEASED;
                    $res->released_at = $now;
                    $res->released_by = $actor->id;
                    $res->release_reason = 'Revisi pesanan: '.$reason;
                    $res->save();
                }

                foreach ($unionProductIds as $pid) {
                    // reserved_stock agregat hanya menahan bagian lama
                    // yang belum terkurangi checklist; bagian terkurangi
                    // sudah keluar dari reserved saat checklist lengkap.
                    $oldStillReserved = isset($releaseSummary[$pid])
                        ? (int) $releaseSummary[$pid]['released_reserved_pieces']
                        : (int) ($activeReservationsByProduct->get($pid) ?? 0);
                    $newReserved = (int) ($newReservedByProduct[$pid] ?? 0);
                    $delta = $newReserved - $oldStillReserved;

                    if ($delta !== 0) {
                        /** @var Product $product */
                        $product = $products->get($pid);
                        $product->reserved_stock = ((int) $product->reserved_stock) + $delta;
                        $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                        $product->save();

                        InventoryBroadcaster::dispatchAfterCommit(
                            $product->id,
                            (int) $product->inventory_revision,
                            'order_revised',
                        );
                    }
                }

                // Replace order_items and create active StockReservations for new lines
                $order->items()->delete();
                foreach ($newLines as $line) {
                    /** @var OrderItem $createdItem */
                    $createdItem = $order->items()->create($line);

                    StockReservation::query()->create([
                        'order_id' => $order->id,
                        'order_item_id' => $createdItem->id,
                        'product_id' => $createdItem->product_id,
                        'owner_id' => $order->owner_id,
                        'reserved_pieces' => (int) $createdItem->total_pieces,
                        'status' => StockReservation::STATUS_ACTIVE,
                    ]);

                    /** @var Product $product */
                    $product = $products->get($createdItem->product_id);
                    $this->stockLocations->createAllocations(
                        $order,
                        $createdItem,
                        null,
                        $product,
                        $allocationPlans[(int) $createdItem->product_id],
                        OrderItemStockAllocation::STATUS_RESERVED,
                    );
                }

                $order->total_amount = $orderTotal->toScale(2, RoundingMode::HalfUp)->__toString();
                if (array_key_exists('notes', $data)) {
                    $order->notes = $data['notes'] !== null ? trim((string) $data['notes']) : null;
                }
                $order->revision_reason = $reason;
                $order->last_revised_at = $now;
                $order->last_revised_by = $actor->id;
                $order->version = ((int) $order->version) + 1;
                $order->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.revised',
                    'changes' => [
                        'order_number' => $order->order_number,
                        'owner_id' => $order->owner_id,
                        'reason' => $reason,
                        'total_amount' => (string) $order->total_amount,
                        'new_items' => $newLines,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_ORDER_REVISE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);
                $this->notifyOrderRevised($order, $actor, $reason);

                return [
                    'order' => $order,
                    'idempotent_replay' => false,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_REVISE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Hapus draft pesanan (soft delete): hanya status draft, sales
     * hanya draft miliknya, admin utama draft di tokonya (scope toko
     * membuat draft toko lain tidak terlihat/404). Hold aktif dilepas
     * dan alokasi lokasinya kembali tersedia; stok fisik tidak
     * berkurang. Jejak siapa/kapan/nomor draft masuk audit log.
     *
     * @return array<string, mixed>
     */
    public function deleteDraft(
        int $orderId,
        User $actor,
        bool $asAdmin = false,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($orderId, $actor, $asAdmin, $ipAddress, $userAgent): array {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if ($order === null) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }

            if ($asAdmin) {
                if (! $actor->isAdministrator()) {
                    return $this->error('FORBIDDEN', 'Hanya admin utama yang dapat menghapus draft lewat endpoint admin.', 403);
                }
            } elseif ($actor->isSales()) {
                if ((int) $order->owner_id !== (int) $actor->id) {
                    return $this->error('FORBIDDEN', 'Anda hanya dapat menghapus draft pesanan milik sendiri.', 403);
                }
            } elseif (! $actor->isAdministrator()) {
                return $this->error('FORBIDDEN', 'Anda tidak memiliki hak akses untuk menghapus draft pesanan.', 403);
            }

            if ($order->status !== Order::STATUS_DRAFT) {
                return $this->error('INVALID_ORDER_STATUS', 'Hanya draft pesanan yang dapat dihapus. Pesanan terkonfirmasi atau final tidak dapat dihapus.', 422);
            }

            $now = now();
            $releasedHolds = [];

            $activeHolds = StockHold::query()
                ->where('order_id', $order->id)
                ->where('status', StockHold::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get();
            foreach ($activeHolds as $hold) {
                $hold->status = $hold->expires_at !== null && $hold->expires_at->isPast()
                    ? StockHold::STATUS_EXPIRED
                    : StockHold::STATUS_RELEASED;
                $hold->released_at = $now;
                $hold->release_reason = 'draft_deleted';
                $hold->save();

                $releasedHolds[] = [
                    'hold_id' => (int) $hold->id,
                    'product_id' => (int) $hold->product_id,
                    'released_pieces' => (int) $hold->held_pieces,
                ];
            }
            $this->stockLocations->releaseOrderHoldAllocations(
                (int) $order->id,
                actor: $actor,
                notes: 'Draft pesanan '.$order->order_number.' dihapus oleh '.$actor->name.' ('.$actor->username.').',
            );

            $orderNumber = $order->order_number;
            $order->deleted_by = $actor->id;
            $order->version = ((int) $order->version) + 1;
            $order->save();
            $order->delete();

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_type' => 'order',
                'entity_id' => $order->id,
                'action' => 'order.draft_deleted',
                'changes' => [
                    'order_number' => $orderNumber,
                    'owner_id' => (int) $order->owner_id,
                    'deleted_by' => (int) $actor->id,
                    'deleted_by_name' => $actor->name,
                    'deleted_by_username' => $actor->username,
                    'deleted_at' => $now->toIso8601String(),
                    'total_amount' => (string) $order->total_amount,
                    'released_holds' => $releasedHolds,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return [
                'deleted' => true,
                'order_id' => (int) $order->id,
                'order_number' => $orderNumber,
            ];
        });
    }

    /**
     * Admin cancels a draft or confirmed order, releasing any active bookings exactly once.
     *
     * @return array<string, mixed>
     */
    public function cancel(
        int $orderId,
        string $idempotencyKey,
        int $expectedVersion,
        string $reason,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $trimmedReason = trim($reason);
        $payloadHash = hash('sha256', (string) json_encode([
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
            'reason' => $trimmedReason,
        ]));

        try {
            return DB::transaction(function () use (
                $orderId,
                $idempotencyKey,
                $payloadHash,
                $expectedVersion,
                $trimmedReason,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_CANCEL)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }

                $order = Order::query()->with('reservations')->lockForUpdate()->find($orderId);
                if ($order === null) {
                    return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
                }

                if (! in_array($order->status, [Order::STATUS_DRAFT, Order::STATUS_CONFIRMED], true)) {
                    return $this->error('INVALID_ORDER_STATUS', 'Pesanan sudah dibatalkan atau sudah difinalisasi.', 422);
                }

                if ((int) $order->version !== $expectedVersion) {
                    return $this->versionConflict($order);
                }

                $now = now();
                $releasedSummary = [];

                if ($order->status === Order::STATUS_DRAFT) {
                    // Hold draft dilepas dan alokasi lokasinya kembali
                    // tersedia di lokasi asal masing-masing.
                    $activeHolds = StockHold::query()
                        ->where('order_id', $order->id)
                        ->where('status', StockHold::STATUS_ACTIVE)
                        ->lockForUpdate()
                        ->get();
                    foreach ($activeHolds as $hold) {
                        $hold->status = $hold->expires_at !== null && $hold->expires_at->isPast()
                            ? StockHold::STATUS_EXPIRED
                            : StockHold::STATUS_RELEASED;
                        $hold->released_at = $now;
                        $hold->release_reason = 'order_cancelled';
                        $hold->save();
                    }
                    $this->stockLocations->releaseOrderHoldAllocations((int) $order->id, actor: $actor, notes: 'Pesanan '.$order->order_number.' dibatalkan: '.$trimmedReason);
                }

                if ($order->status === Order::STATUS_CONFIRMED) {
                    // Reservasi lokasi kembali ke lokasi asal alokasi.
                    // Sebelum checklist lengkap: stok fisik tidak
                    // berkurang dan tidak berubah, hanya reservasi
                    // dilepas. Setelah checklist lengkap: bagian yang
                    // sudah terkurangi di-restock ke lokasi asal.
                    // Keduanya tercatat log per lokasi.
                    $releaseSummary = $this->stockLocations->releaseOrderReservedAllocations(
                        (int) $order->id,
                        $actor,
                        StockMovement::TYPE_CANCEL_RESTOCK,
                        'Pesanan '.$order->order_number.' dibatalkan: '.$trimmedReason,
                    );

                    $activeReservations = $order->reservations->where('status', StockReservation::STATUS_ACTIVE);
                    $productIds = $activeReservations->pluck('product_id')->unique()->sort()->values()->all();

                    $products = Product::query()
                        ->whereIn('id', $productIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    // reserved_stock agregat hanya turun sebesar bagian
                    // yang masih ter-reservasi (belum terkurangi
                    // checklist); bagian terkurangi sudah keluar dari
                    // reserved saat checklist lengkap.
                    foreach ($products as $product) {
                        $releasedReserved = isset($releaseSummary[$product->id])
                            ? (int) $releaseSummary[$product->id]['released_reserved_pieces']
                            : (int) $activeReservations
                                ->where('product_id', $product->id)
                                ->sum('reserved_pieces');
                        if ($releasedReserved > 0) {
                            $product->reserved_stock = max(0, ((int) $product->reserved_stock) - $releasedReserved);
                        }
                        $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                        $product->save();

                        InventoryBroadcaster::dispatchAfterCommit(
                            $product->id,
                            (int) $product->inventory_revision,
                            'order_cancelled',
                        );
                    }

                    foreach ($activeReservations as $res) {
                        $res->status = StockReservation::STATUS_RELEASED;
                        $res->released_at = $now;
                        $res->released_by = $actor->id;
                        $res->release_reason = $trimmedReason;
                        $res->save();

                        $releasedSummary[] = [
                            'product_id' => $res->product_id,
                            'released_pieces' => (int) $res->reserved_pieces,
                            'restocked_pieces' => (int) ($releaseSummary[$res->product_id]['restocked_pieces'] ?? 0),
                        ];
                    }
                }

                $order->status = Order::STATUS_CANCELLED;
                $order->cancel_reason = $trimmedReason;
                $order->cancelled_at = $now;
                $order->cancelled_by = $actor->id;
                $order->version = ((int) $order->version) + 1;
                $order->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'order',
                    'entity_id' => $order->id,
                    'action' => 'order.cancelled',
                    'changes' => [
                        'order_number' => $order->order_number,
                        'owner_id' => $order->owner_id,
                        'reason' => $trimmedReason,
                        'released_reservations' => $releasedSummary,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_ORDER_CANCEL,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'order',
                    'resource_id' => $order->id,
                ]);

                $order->load(['owner', 'items.stockAllocations.stockLocation']);
                $this->notifyOrderCancelled($order, $actor, $trimmedReason);

                return [
                    'order' => $order,
                    'idempotent_replay' => false,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_ORDER_CANCEL)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingOrderKey($existingKey, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Konfirmasi pesanan: sales mengonfirmasi pesanan sendiri ->
     * admin diberi tahu pesanan siap difinalisasi (finalisasi memang
     * langkah admin berikutnya, bukan konfirmasi admin kedua).
     * Admin mengonfirmasi pesanan sales -> sales pemilik diberi tahu.
     */
    private function notifyOrderConfirmed(Order $order, User $actor): void
    {
        $summary = "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} senilai "
            .AppNotificationService::rupiah((string) $order->total_amount);

        // Gudang: pesanan terkonfirmasi masuk checklist pengambilan
        // barang. Tanpa nilai uang (gudang tidak melihat harga/modal).
        $this->notifications->notifyChecklistLocationUsers(
            storeId: (int) $order->store_id,
            exceptUserId: (int) $actor->id,
            type: 'warehouse_checklist.ready',
            title: 'Pesanan siap dicek gudang',
            body: "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
                ."sudah terkonfirmasi oleh {$actor->name} dan masuk checklist gudang.",
            targetType: 'order',
            targetId: (int) $order->id,
            targetPath: "/gudang/checklist/{$order->id}",
            dedupeKey: "warehouse_checklist:{$order->id}:ready:confirmed",
            orderId: (int) $order->id,
        );

        if ($actor->isSales()) {
            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'order.confirmed_by_sales',
                title: 'Pesanan terkonfirmasi, siap difinalisasi',
                body: "{$summary} sudah dikonfirmasi oleh {$actor->name} dan siap difinalisasi.",
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/pesanan/{$order->id}",
                dedupeKey: "order:{$order->id}:confirmed",
            );

            return;
        }

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $order->owner_id,
            exceptUserId: (int) $actor->id,
            type: 'order.confirmed_by_admin',
            title: 'Pesanan Anda dikonfirmasi admin',
            body: "{$summary} sudah dikonfirmasi oleh {$actor->name} dan menunggu finalisasi.",
            targetType: 'order',
            targetId: (int) $order->id,
            targetPath: $this->orderPathForOwner($order),
            dedupeKey: "order:{$order->id}:confirmed",
            storeId: (int) $order->store_id,
        );
    }

    /**
     * Revisi pesanan terkonfirmasi. Rute saat ini hanya untuk admin,
     * jadi penerima utamanya sales pemilik; jalur sales tetap
     * ditangani bila suatu saat dibuka.
     */
    private function notifyOrderRevised(Order $order, User $actor, string $reason): void
    {
        $dedupeKey = "order:{$order->id}:revised:v{$order->version}";
        $summary = "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
            ."direvisi oleh {$actor->name}. Alasan: {$reason}";

        if ($actor->isSales()) {
            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'order.revised_by_sales',
                title: 'Pesanan direvisi sales',
                body: $summary,
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/pesanan/{$order->id}",
                dedupeKey: $dedupeKey,
            );

            return;
        }

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $order->owner_id,
            exceptUserId: (int) $actor->id,
            type: 'order.revised_by_admin',
            title: 'Pesanan Anda direvisi admin',
            body: $summary,
            targetType: 'order',
            targetId: (int) $order->id,
            targetPath: $this->orderPathForOwner($order),
            dedupeKey: $dedupeKey,
            storeId: (int) $order->store_id,
        );
    }

    /**
     * Pembatalan pesanan. Rute saat ini hanya untuk admin, jadi
     * penerima utamanya sales pemilik; jalur sales tetap ditangani
     * bila suatu saat dibuka.
     */
    private function notifyOrderCancelled(Order $order, User $actor, string $reason): void
    {
        $summary = "Pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
            ."dibatalkan oleh {$actor->name}. Alasan: {$reason}";

        if ($actor->isSales()) {
            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'order.cancelled_by_sales',
                title: 'Pesanan dibatalkan sales',
                body: $summary,
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/pesanan/{$order->id}",
                dedupeKey: "order:{$order->id}:cancelled",
            );

            return;
        }

        $this->notifications->notifySalesOwner(
            salesOwnerId: (int) $order->owner_id,
            exceptUserId: (int) $actor->id,
            type: 'order.cancelled_by_admin',
            title: 'Pesanan Anda dibatalkan admin',
            body: $summary,
            targetType: 'order',
            targetId: (int) $order->id,
            targetPath: $this->orderPathForOwner($order),
            dedupeKey: "order:{$order->id}:cancelled",
            storeId: (int) $order->store_id,
        );
    }

    private function orderPathForOwner(Order $order): string
    {
        $prefix = $order->owner?->isAdministrator() ? '/admin' : '/sales';

        return "{$prefix}/pesanan/{$order->id}";
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function normalizeInputItems(array $items): array
    {
        return array_map(static fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'input_quantity' => (int) $item['input_quantity'],
            'input_unit' => (string) $item['input_unit'],
            'expected_pieces_per_box' => isset($item['expected_pieces_per_box']) ? (int) $item['expected_pieces_per_box'] : null,
            'expected_unit_price' => isset($item['expected_unit_price']) && $item['expected_unit_price'] !== null
                ? ProductNameMatcher::formatDecimal($item['expected_unit_price'])
                : null,
        ], $items);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveCustomer(array $data, bool $requireCustomer): array
    {
        if (! empty($data['customer_id'])) {
            $customer = Customer::query()->find((int) $data['customer_id']);
            if ($customer === null || ! $customer->is_active) {
                return $this->error(
                    'CUSTOMER_INACTIVE',
                    'Customer langganan tidak ditemukan atau berstatus nonaktif.',
                    422,
                );
            }

            return [
                'customer_id' => $customer->id,
                'customer_type' => Order::CUSTOMER_TYPE_MASTER,
                'customer_name_snapshot' => $customer->name,
            ];
        }

        $manualName = isset($data['customer_name']) && $data['customer_name'] !== null
            ? Customer::normalizeDisplayName((string) $data['customer_name'])
            : '';

        if ($requireCustomer && $manualName === '') {
            return $this->error(
                'CUSTOMER_REQUIRED',
                'Customer langganan atau nama customer manual wajib diisi.',
                422,
            );
        }

        return [
            'customer_id' => null,
            'customer_type' => Order::CUSTOMER_TYPE_MANUAL,
            'customer_name_snapshot' => $manualName,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $normalizedItems
     * @param  Collection<int, Product>  $products
     * @return array<string, mixed>
     */
    private function buildItemsFromMaster(array $normalizedItems, Collection $products): array
    {
        $lines = [];
        $orderTotal = BigDecimal::zero();

        foreach ($normalizedItems as $input) {
            /** @var Product|null $product */
            $product = $products->get($input['product_id']);
            if ($product === null || ! $product->is_active) {
                return $this->error(
                    'PRODUCT_INACTIVE',
                    'Satu atau lebih barang tidak ditemukan, nonaktif, atau sudah dihapus.',
                    422,
                    ['product_id' => $input['product_id']],
                );
            }

            $piecesPerBox = (int) $product->pieces_per_box;
            $unitPrice = $input['input_unit'] === OrderItem::UNIT_BOX
                ? (string) $product->selling_price_box
                : (string) $product->selling_price_piece;

            $totalPieces = $input['input_unit'] === OrderItem::UNIT_BOX
                ? $input['input_quantity'] * $piecesPerBox
                : $input['input_quantity'];

            $lineTotal = BelowCostEvaluator::multiplyDecimal($unitPrice, $input['input_quantity']);
            $orderTotal = $orderTotal->plus($lineTotal);

            $lines[] = [
                'product_id' => $product->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'input_quantity' => $input['input_quantity'],
                'input_unit' => $input['input_unit'],
                'snapshot_pieces_per_box' => $piecesPerBox,
                'total_pieces' => $totalPieces,
                'unit_price_snapshot' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return [
            'lines' => $lines,
            'total_amount' => $orderTotal->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingOrderKey(IdempotencyKey $existingKey, string $payloadHash): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return $this->error(
                'IDEMPOTENCY_CONFLICT',
                'Idempotency key sudah digunakan dengan payload yang berbeda.',
                409,
            );
        }

        $order = Order::query()->with(['owner', 'items'])->findOrFail($existingKey->resource_id);

        return [
            'order' => $order,
            'idempotent_replay' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function versionConflict(Order $order): array
    {
        $order->load(['owner', 'items.stockAllocations.stockLocation']);

        return $this->error(
            'VERSION_CONFLICT',
            'Data pesanan telah berubah. Muat ulang data terbaru sebelum melanjutkan.',
            409,
            [
                'current_version' => (int) $order->version,
                'current_order' => $order->toApiArray(includeItems: true),
            ],
        );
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

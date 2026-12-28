<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Support\InventoryBroadcaster;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockOperationService
{
    public function __construct(
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * Execute operations A-D: mark_unsellable, receive_unsellable, restore_sellable, write_off_unsellable.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function executeConditionOperation(
        string $operationType,
        string $idempotencyKey,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $productId = (int) $data['product_id'];
        $inputQuantity = (int) $data['input_quantity'];
        $inputUnit = (string) $data['input_unit'];
        $expectedPiecesPerBox = isset($data['expected_pieces_per_box']) ? (int) $data['expected_pieces_per_box'] : null;
        $reason = trim((string) $data['reason']);
        $externalReference = isset($data['external_reference']) && $data['external_reference'] !== null
            ? trim((string) $data['external_reference'])
            : null;
        $correctionOfOperationId = isset($data['correction_of_operation_id'])
            ? (int) $data['correction_of_operation_id']
            : null;
        $stockLocationId = isset($data['stock_location_id']) && $data['stock_location_id'] !== null
            ? (int) $data['stock_location_id']
            : null;

        $payloadHash = hash('sha256', (string) json_encode([
            'operation_type' => $operationType,
            'stock_location_id' => $stockLocationId,
            'product_id' => $productId,
            'input_quantity' => $inputQuantity,
            'input_unit' => $inputUnit,
            'expected_pieces_per_box' => $expectedPiecesPerBox,
            'reason' => $reason,
            'external_reference' => $externalReference,
            'correction_of_operation_id' => $correctionOfOperationId,
        ]));

        try {
            return DB::transaction(function () use (
                $operationType,
                $idempotencyKey,
                $payloadHash,
                $productId,
                $inputQuantity,
                $inputUnit,
                $expectedPiecesPerBox,
                $reason,
                $externalReference,
                $correctionOfOperationId,
                $stockLocationId,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existing = StockOperation::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $this->resolveExistingOperation($existing, $payloadHash);
                }

                $product = Product::query()->lockForUpdate()->find($productId);
                if ($product === null) {
                    return $this->error('PRODUCT_NOT_FOUND', 'Barang tidak ditemukan atau sudah dihapus.', 404);
                }

                if (! $product->is_active) {
                    return $this->error('PRODUCT_INACTIVE', 'Barang berstatus nonaktif dan tidak dapat diproses.', 422);
                }

                $location = $this->stockLocations->resolveLocation((int) $product->store_id, $stockLocationId);
                if ($location === null || ! $location->is_active) {
                    return $this->error(
                        'STOCK_LOCATION_INVALID',
                        'Lokasi stok tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                        422,
                        ['stock_location_id' => $stockLocationId],
                    );
                }

                if (
                    $inputUnit === StockReceiptItem::UNIT_BOX
                    && $expectedPiecesPerBox !== null
                    && (int) $product->pieces_per_box !== $expectedPiecesPerBox
                ) {
                    return $this->error(
                        'PIECES_PER_BOX_CONFLICT',
                        'Konfigurasi isi dus produk telah berubah sejak preview. Periksa ulang sebelum menyimpan.',
                        409,
                        [
                            'product_id' => $product->id,
                            'item_code' => $product->item_code,
                            'expected_pieces_per_box' => $expectedPiecesPerBox,
                            'current_pieces_per_box' => (int) $product->pieces_per_box,
                        ],
                    );
                }

                $snapshotPiecesPerBox = (int) $product->pieces_per_box;
                $totalPieces = $inputUnit === StockReceiptItem::UNIT_BOX
                    ? $inputQuantity * $snapshotPiecesPerBox
                    : $inputQuantity;

                $sellableBefore = (int) $product->sellable_stock;
                $reservedBefore = (int) $product->reserved_stock;
                $activeTempHolds = (int) StockHold::query()
                    ->where('product_id', $product->id)
                    ->active()
                    ->lockForUpdate()
                    ->sum('held_pieces');
                $availableBefore = $sellableBefore - $reservedBefore - $activeTempHolds;
                $unsellableBefore = (int) $product->unsellable_stock;

                if ($operationType === StockOperation::TYPE_MARK_UNSELLABLE && $availableBefore < $totalPieces) {
                    return $this->error(
                        'INSUFFICIENT_STOCK',
                        'Stok tersedia tidak mencukupi karena sebagian stok sedang dibooking atau di-hold. Selesaikan atau revisi booking/hold terkait terlebih dahulu.',
                        422,
                        [
                            'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                            'sellable_stock' => $sellableBefore,
                            'reserved_stock' => $reservedBefore,
                            'temp_reserved_stock' => $activeTempHolds,
                            'available' => $availableBefore,
                            'requested' => $totalPieces,
                        ],
                    );
                }

                if (
                    in_array($operationType, [StockOperation::TYPE_RESTORE_SELLABLE, StockOperation::TYPE_WRITE_OFF_UNSELLABLE], true)
                    && $unsellableBefore < $totalPieces
                ) {
                    return $this->error(
                        'INSUFFICIENT_STOCK',
                        'Stok tidak layak jual tidak mencukupi untuk operasi ini.',
                        422,
                        [
                            'stock_bucket' => StockMovement::BUCKET_UNSELLABLE,
                            'available' => $unsellableBefore,
                            'requested' => $totalPieces,
                        ],
                    );
                }

                $sellableAfter = $sellableBefore;
                $unsellableAfter = $unsellableBefore;
                $opBucket = match ($operationType) {
                    StockOperation::TYPE_RECEIVE_UNSELLABLE,
                    StockOperation::TYPE_WRITE_OFF_UNSELLABLE => StockMovement::BUCKET_UNSELLABLE,
                    default => null,
                };

                match ($operationType) {
                    StockOperation::TYPE_MARK_UNSELLABLE => [
                        $sellableAfter = $sellableBefore - $totalPieces,
                        $unsellableAfter = $unsellableBefore + $totalPieces,
                    ],
                    StockOperation::TYPE_RECEIVE_UNSELLABLE => [
                        $unsellableAfter = $unsellableBefore + $totalPieces,
                    ],
                    StockOperation::TYPE_RESTORE_SELLABLE => [
                        $unsellableAfter = $unsellableBefore - $totalPieces,
                        $sellableAfter = $sellableBefore + $totalPieces,
                    ],
                    StockOperation::TYPE_WRITE_OFF_UNSELLABLE => [
                        $unsellableAfter = $unsellableBefore - $totalPieces,
                    ],
                };

                // Pengurangan sellable diambil dari lokasi terpilih,
                // atau store dulu lalu gudang luar bila tidak dipilih,
                // tanpa menyentuh bagian ter-reservasi/ter-hold.
                if ($operationType === StockOperation::TYPE_MARK_UNSELLABLE) {
                    $locationAvailable = collect($this->stockLocations->availabilityByLocation($product))
                        ->when($stockLocationId !== null, fn ($c) => $c->where('location.id', $stockLocationId))
                        ->sum('available_pieces');
                    if ($locationAvailable < $totalPieces) {
                        return $this->error(
                            'INSUFFICIENT_STOCK',
                            'Stok tersedia di lokasi aktif tidak mencukupi untuk operasi ini.',
                            422,
                            ['available' => $locationAvailable, 'requested' => $totalPieces],
                        );
                    }
                }

                $now = now();
                $operation = StockOperation::query()->create([
                    'operation_number' => 'OPR-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'operation_type' => $operationType,
                    'product_id' => $product->id,
                    'stock_location_id' => $location->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'stock_bucket' => $opBucket,
                    'input_quantity' => $inputQuantity,
                    'input_unit' => $inputUnit,
                    'snapshot_pieces_per_box' => $snapshotPiecesPerBox,
                    'total_pieces' => $totalPieces,
                    'no_op' => false,
                    'reason' => $reason,
                    'external_reference' => $externalReference,
                    'correction_of_operation_id' => $correctionOfOperationId,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'actor_id' => $actor->id,
                    'posted_at' => $now,
                ]);

                $locationRowsBefore = $this->stockLocations->ensureProductRows($product);
                $locationRowBefore = $locationRowsBefore->get((int) $location->id);
                $locationBalanceBefore = $locationRowBefore !== null ? (int) $locationRowBefore->quantity_pieces : 0;
                $locationReservedBefore = $locationRowBefore !== null ? (int) $locationRowBefore->reserved_pieces : 0;

                if ($operationType === StockOperation::TYPE_MARK_UNSELLABLE) {
                    $this->stockLocations->decreaseAvailableQuantity($product, $totalPieces, $stockLocationId);
                } elseif ($operationType === StockOperation::TYPE_RESTORE_SELLABLE) {
                    $this->stockLocations->ensureProductRows($product);
                    $this->stockLocations->addQuantityToLocation($product, (int) $location->id, $totalPieces);
                }

                $product->sellable_stock = $sellableAfter;
                $product->unsellable_stock = $unsellableAfter;
                $product->has_stock_history = true;
                $product->version = ((int) $product->version) + 1;
                $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                $product->save();

                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'stock_operation',
                );

                $pairGroupId = in_array($operationType, [
                    StockOperation::TYPE_MARK_UNSELLABLE,
                    StockOperation::TYPE_RESTORE_SELLABLE,
                ], true) ? (string) Str::uuid() : null;

                if ($sellableAfter !== $sellableBefore) {
                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'stock_location_id' => $location->id,
                        'from_stock_location_id' => $sellableAfter < $sellableBefore ? $location->id : null,
                        'to_stock_location_id' => $sellableAfter > $sellableBefore ? $location->id : null,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                        'movement_type' => $operationType,
                        'quantity_delta' => $sellableAfter - $sellableBefore,
                        'balance_before' => $sellableBefore,
                        'balance_after' => $sellableAfter,
                        'location_balance_before' => $locationBalanceBefore,
                        'location_balance_after' => $locationBalanceBefore + ($sellableAfter - $sellableBefore),
                        'reserved_before' => $locationReservedBefore,
                        'reserved_after' => $locationReservedBefore,
                        'reference_type' => 'stock_operation',
                        'reference_id' => $operation->id,
                        'pair_group_id' => $pairGroupId,
                        'actor_id' => $actor->id,
                        'notes' => $reason,
                    ]);
                }

                if ($unsellableAfter !== $unsellableBefore) {
                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'stock_location_id' => $location->id,
                        'from_stock_location_id' => $unsellableAfter < $unsellableBefore ? $location->id : null,
                        'to_stock_location_id' => $unsellableAfter > $unsellableBefore ? $location->id : null,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => StockMovement::BUCKET_UNSELLABLE,
                        'movement_type' => $operationType,
                        'quantity_delta' => $unsellableAfter - $unsellableBefore,
                        'balance_before' => $unsellableBefore,
                        'balance_after' => $unsellableAfter,
                        'location_balance_before' => $unsellableBefore,
                        'location_balance_after' => $unsellableAfter,
                        'reserved_before' => $locationReservedBefore,
                        'reserved_after' => $locationReservedBefore,
                        'reference_type' => 'stock_operation',
                        'reference_id' => $operation->id,
                        'pair_group_id' => $pairGroupId,
                        'actor_id' => $actor->id,
                        'notes' => $reason,
                    ]);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'stock_operation',
                    'entity_id' => $operation->id,
                    'action' => 'stock_operation.'.$operationType,
                    'changes' => [
                        'operation_number' => $operation->operation_number,
                        'product_id' => $product->id,
                        'sellable_before' => $sellableBefore,
                        'sellable_after' => $sellableAfter,
                        'unsellable_before' => $unsellableBefore,
                        'unsellable_after' => $unsellableAfter,
                        'reason' => $reason,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                $operation->load(['product', 'actor', 'movements.product', 'movements.actor']);

                return [
                    'operation' => $operation,
                    'product' => $product,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existing = StockOperation::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $this->resolveExistingOperation($existing, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * Execute operation E: physical stock_adjustment on either sellable or unsellable bucket.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function executeAdjustment(
        string $idempotencyKey,
        array $data,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $productId = (int) $data['product_id'];
        $stockBucket = (string) $data['stock_bucket'];
        $countedPhysicalQty = (int) $data['counted_physical_qty'];
        $expectedVersion = (int) $data['expected_version'];
        $expectedSystemBalance = (int) $data['expected_system_balance'];
        $reason = trim((string) $data['reason']);
        $externalReference = isset($data['external_reference']) && $data['external_reference'] !== null
            ? trim((string) $data['external_reference'])
            : null;
        $correctionOfOperationId = isset($data['correction_of_operation_id'])
            ? (int) $data['correction_of_operation_id']
            : null;
        // Dengan stock_location_id, counted/expected adalah saldo qty
        // lokasi itu; tanpa lokasi, saldo total agregat (legacy).
        $stockLocationId = isset($data['stock_location_id']) && $data['stock_location_id'] !== null
            ? (int) $data['stock_location_id']
            : null;

        $payloadHash = hash('sha256', (string) json_encode([
            'operation_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
            'stock_location_id' => $stockLocationId,
            'product_id' => $productId,
            'stock_bucket' => $stockBucket,
            'counted_physical_qty' => $countedPhysicalQty,
            'expected_version' => $expectedVersion,
            'expected_system_balance' => $expectedSystemBalance,
            'reason' => $reason,
            'external_reference' => $externalReference,
            'correction_of_operation_id' => $correctionOfOperationId,
        ]));

        try {
            return DB::transaction(function () use (
                $idempotencyKey,
                $payloadHash,
                $productId,
                $stockBucket,
                $countedPhysicalQty,
                $expectedVersion,
                $expectedSystemBalance,
                $reason,
                $externalReference,
                $correctionOfOperationId,
                $stockLocationId,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existing = StockOperation::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $this->resolveExistingOperation($existing, $payloadHash);
                }

                $product = Product::query()->lockForUpdate()->find($productId);
                if ($product === null) {
                    return $this->error('PRODUCT_NOT_FOUND', 'Barang tidak ditemukan atau sudah dihapus.', 404);
                }

                if (! $product->is_active) {
                    return $this->error('PRODUCT_INACTIVE', 'Barang berstatus nonaktif dan tidak dapat diproses.', 422);
                }

                $location = $stockLocationId !== null
                    ? $this->stockLocations->resolveLocation((int) $product->store_id, $stockLocationId)
                    : null;
                if ($stockLocationId !== null && ($location === null || ! $location->is_active)) {
                    return $this->error(
                        'STOCK_LOCATION_INVALID',
                        'Lokasi stok tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                        422,
                        ['stock_location_id' => $stockLocationId],
                    );
                }

                $locationEntry = null;
                if ($location !== null && $stockBucket === StockMovement::BUCKET_SELLABLE) {
                    $locationEntry = collect($this->stockLocations->availabilityByLocation($product))
                        ->firstWhere('location.id', (int) $location->id);
                }

                $currentBucketBalance = $stockBucket === StockMovement::BUCKET_SELLABLE
                    ? (int) ($locationEntry['quantity_pieces'] ?? $product->sellable_stock)
                    : (int) $product->unsellable_stock;

                if ((int) $product->version !== $expectedVersion || $currentBucketBalance !== $expectedSystemBalance) {
                    return $this->error(
                        'STOCK_SNAPSHOT_CONFLICT',
                        'Saldo atau versi barang telah berubah sejak form dibuka. Muat ulang data terbaru sebelum menyimpan penyesuaian.',
                        409,
                        [
                            'current_version' => (int) $product->version,
                            'stock_bucket' => $stockBucket,
                            'current_bucket_balance' => $currentBucketBalance,
                            'current_sellable_stock' => (int) $product->sellable_stock,
                            'current_unsellable_stock' => (int) $product->unsellable_stock,
                        ],
                    );
                }

                $activeTempHolds = (int) StockHold::query()
                    ->where('product_id', $product->id)
                    ->active()
                    ->lockForUpdate()
                    ->sum('held_pieces');
                $totalHeldAndReserved = $locationEntry !== null
                    ? (int) $locationEntry['reserved_pieces'] + (int) $locationEntry['held_pieces']
                    : (int) $product->reserved_stock + $activeTempHolds;

                if ($stockBucket === StockMovement::BUCKET_SELLABLE && $countedPhysicalQty < $totalHeldAndReserved) {
                    return $this->error(
                        'ADJUSTMENT_BELOW_RESERVED_STOCK',
                        'Selesaikan atau revisi booking terkait terlebih dahulu.',
                        422,
                        [
                            'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                            'counted_physical_qty' => $countedPhysicalQty,
                            'reserved_stock' => (int) $product->reserved_stock,
                            'temp_reserved_stock' => $activeTempHolds,
                        ],
                    );
                }

                $delta = $countedPhysicalQty - $currentBucketBalance;
                $isNoOp = $delta === 0;

                // Penurunan agregat tanpa lokasi diambil store dulu
                // lalu gudang luar; pastikan tersedia di lokasi aktif.
                if ($stockBucket === StockMovement::BUCKET_SELLABLE && $location === null && $delta < 0) {
                    $locationAvailable = collect($this->stockLocations->availabilityByLocation($product))
                        ->sum('available_pieces');
                    if ($locationAvailable < -$delta) {
                        return $this->error(
                            'ADJUSTMENT_BELOW_RESERVED_STOCK',
                            'Stok tersedia di lokasi aktif tidak mencukupi untuk penurunan ini. Periksa lokasi nonaktif atau booking terkait.',
                            422,
                            ['available_pieces' => $locationAvailable, 'requested_decrease' => -$delta],
                        );
                    }
                }

                $aggregateBalanceBefore = $stockBucket === StockMovement::BUCKET_SELLABLE
                    ? (int) $product->sellable_stock
                    : (int) $product->unsellable_stock;
                $aggregateBalanceAfter = $aggregateBalanceBefore + $delta;
                $now = now();

                $operation = StockOperation::query()->create([
                    'operation_number' => 'OPR-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'operation_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
                    'product_id' => $product->id,
                    'stock_location_id' => $location?->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'stock_bucket' => $stockBucket,
                    'total_pieces' => abs($delta),
                    'counted_physical_qty' => $countedPhysicalQty,
                    'system_balance_before' => $currentBucketBalance,
                    'system_balance_after' => $countedPhysicalQty,
                    'delta_pieces' => $delta,
                    'no_op' => $isNoOp,
                    'reason' => $reason,
                    'external_reference' => $externalReference,
                    'correction_of_operation_id' => $correctionOfOperationId,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'actor_id' => $actor->id,
                    'posted_at' => $now,
                ]);

                if (! $isNoOp) {
                    if ($stockBucket === StockMovement::BUCKET_SELLABLE) {
                        if ($location !== null) {
                            $this->stockLocations->ensureProductRows($product);
                            $this->stockLocations->addQuantityToLocation($product, (int) $location->id, $delta);
                        } elseif ($delta > 0) {
                            $storeLocation = $this->stockLocations->ensureStoreLocation((int) $product->store_id);
                            $this->stockLocations->ensureProductRows($product);
                            $this->stockLocations->addQuantityToLocation($product, (int) $storeLocation->id, $delta);
                        } else {
                            $this->stockLocations->decreaseAvailableQuantity($product, -$delta);
                        }
                        $product->sellable_stock = $aggregateBalanceAfter;
                    } else {
                        $product->unsellable_stock = $countedPhysicalQty;
                    }
                    $product->has_stock_history = true;
                    $product->version = ((int) $product->version) + 1;
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();

                    InventoryBroadcaster::dispatchAfterCommit(
                        $product->id,
                        (int) $product->inventory_revision,
                        'stock_adjustment',
                    );

                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'stock_location_id' => $location?->id,
                        'from_stock_location_id' => $delta < 0 ? $location?->id : null,
                        'to_stock_location_id' => $delta > 0 ? $location?->id : null,
                        'item_code_snapshot' => $product->item_code,
                        'product_name_snapshot' => $product->name,
                        'stock_bucket' => $stockBucket,
                        'movement_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
                        'quantity_delta' => $delta,
                        'balance_before' => $aggregateBalanceBefore,
                        'balance_after' => $aggregateBalanceAfter,
                        'location_balance_before' => $currentBucketBalance,
                        'location_balance_after' => $countedPhysicalQty,
                        'reserved_before' => $locationEntry !== null ? (int) $locationEntry['reserved_pieces'] : (int) $product->reserved_stock,
                        'reserved_after' => $locationEntry !== null ? (int) $locationEntry['reserved_pieces'] : (int) $product->reserved_stock,
                        'reference_type' => 'stock_operation',
                        'reference_id' => $operation->id,
                        'actor_id' => $actor->id,
                        'notes' => $reason,
                    ]);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'stock_operation',
                    'entity_id' => $operation->id,
                    'action' => $isNoOp ? 'stock_operation.adjustment_no_op' : 'stock_operation.stock_adjustment',
                    'changes' => [
                        'operation_number' => $operation->operation_number,
                        'product_id' => $product->id,
                        'stock_bucket' => $stockBucket,
                        'balance_before' => $currentBucketBalance,
                        'balance_after' => $countedPhysicalQty,
                        'delta_pieces' => $delta,
                        'no_op' => $isNoOp,
                        'reason' => $reason,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                $operation->load(['product', 'actor', 'movements.product', 'movements.actor']);

                return [
                    'operation' => $operation,
                    'product' => $product,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existing = StockOperation::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $this->resolveExistingOperation($existing, $payloadHash);
                }
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingOperation(StockOperation $existing, string $payloadHash): array
    {
        if ($existing->payload_hash !== $payloadHash) {
            return $this->error(
                'IDEMPOTENCY_CONFLICT',
                'Idempotency key sudah digunakan dengan payload yang berbeda.',
                409,
            );
        }

        $existing->load(['product', 'actor', 'movements.product', 'movements.actor']);

        return [
            'operation' => $existing,
            'product' => $existing->product,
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

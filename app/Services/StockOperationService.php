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

        $payloadHash = hash('sha256', (string) json_encode([
            'operation_type' => $operationType,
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

                $now = now();
                $operation = StockOperation::query()->create([
                    'operation_number' => 'OPR-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'operation_type' => $operationType,
                    'product_id' => $product->id,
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
                        'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                        'movement_type' => $operationType,
                        'quantity_delta' => $sellableAfter - $sellableBefore,
                        'balance_before' => $sellableBefore,
                        'balance_after' => $sellableAfter,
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
                        'stock_bucket' => StockMovement::BUCKET_UNSELLABLE,
                        'movement_type' => $operationType,
                        'quantity_delta' => $unsellableAfter - $unsellableBefore,
                        'balance_before' => $unsellableBefore,
                        'balance_after' => $unsellableAfter,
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

        $payloadHash = hash('sha256', (string) json_encode([
            'operation_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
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

                $currentBucketBalance = $stockBucket === StockMovement::BUCKET_SELLABLE
                    ? (int) $product->sellable_stock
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
                $totalHeldAndReserved = (int) $product->reserved_stock + $activeTempHolds;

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
                $now = now();

                $operation = StockOperation::query()->create([
                    'operation_number' => 'OPR-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
                    'operation_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
                    'product_id' => $product->id,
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
                        $product->sellable_stock = $countedPhysicalQty;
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
                        'stock_bucket' => $stockBucket,
                        'movement_type' => StockOperation::TYPE_STOCK_ADJUSTMENT,
                        'quantity_delta' => $delta,
                        'balance_before' => $currentBucketBalance,
                        'balance_after' => $countedPhysicalQty,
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

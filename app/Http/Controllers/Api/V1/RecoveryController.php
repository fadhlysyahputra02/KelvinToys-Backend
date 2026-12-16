<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\StockOperation;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RecoveryController extends Controller
{
    private const ADMIN_ONLY_OPERATIONS = [
        IdempotencyKey::OP_UNIFIED_PRODUCT_CREATE,
        IdempotencyKey::OP_ORDER_REVISE,
        IdempotencyKey::OP_ORDER_CANCEL,
        IdempotencyKey::OP_ORDER_FINALIZE,
        IdempotencyKey::OP_RETURN_CREATE,
        IdempotencyKey::OP_RETURN_REFUND,
        IdempotencyKey::OP_RETURN_INSPECT,
        'inventory.initial_stock',
        'inventory.restock',
        'inventory.mark_unsellable',
        'inventory.receive_unsellable',
        'inventory.restore_sellable',
        'inventory.write_off_unsellable',
        'inventory.adjust',
    ];

    private const SHARED_OPERATIONS = [
        IdempotencyKey::OP_ORDER_CREATE,
        IdempotencyKey::OP_ORDER_CONFIRM,
        IdempotencyKey::OP_DRAFT_HOLD_LINE,
        IdempotencyKey::OP_DRAFT_HOLD_REACQUIRE,
    ];

    public function showOperation(Request $request): JsonResponse
    {
        $allOps = array_merge(self::ADMIN_ONLY_OPERATIONS, self::SHARED_OPERATIONS);

        $validated = $request->validate([
            'operation' => ['required', 'string', Rule::in($allOps)],
            'idempotency_key' => ['required', 'string', 'min:4', 'max:128'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $operation = (string) $validated['operation'];
        $idempotencyKey = trim((string) $validated['idempotency_key']);
        $windowDays = (int) config('idempotency.recovery_window_days', 30);
        $cutoff = now()->subDays($windowDays);

        if (in_array($operation, self::ADMIN_ONLY_OPERATIONS, true) && ! $actor->isAdministrator()) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki izin untuk melakukan tindakan ini.',
                403
            );
        }

        if (in_array($operation, ['inventory.initial_stock', 'inventory.restock'], true)) {
            return $this->lookupReceipt($operation, $idempotencyKey, $actor, $windowDays, $cutoff);
        }

        if (str_starts_with($operation, 'inventory.')) {
            return $this->lookupStockOperation($operation, $idempotencyKey, $actor, $windowDays, $cutoff);
        }

        return $this->lookupIdempotencyKey($operation, $idempotencyKey, $actor, $windowDays, $cutoff);
    }

    private function lookupReceipt(
        string $operation,
        string $idempotencyKey,
        User $actor,
        int $windowDays,
        \DateTimeInterface $cutoff,
    ): JsonResponse {
        $type = $operation === 'inventory.initial_stock'
            ? StockReceipt::TYPE_INITIAL_STOCK
            : StockReceipt::TYPE_RESTOCK;

        $receipt = StockReceipt::query()
            ->with(['creator', 'items.product'])
            ->where('type', $type)
            ->where('created_by', $actor->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($receipt === null) {
            return $this->unknownResponse($operation, $idempotencyKey, $windowDays);
        }

        if ($receipt->created_at !== null && $receipt->created_at->lt($cutoff)) {
            return $this->expiredResponse($operation, $idempotencyKey, $windowDays, $receipt->created_at);
        }

        return ApiResponse::success([
            'operation' => $operation,
            'idempotency_key' => $idempotencyKey,
            'recovery_status' => 'succeeded',
            'found' => true,
            'safe_to_retry_same_key' => true,
            'safe_to_assume_not_processed' => false,
            'recovery_window_days' => $windowDays,
            'recorded_at' => $receipt->created_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
            'resource_type' => 'stock_receipt',
            'resource_id' => $receipt->id,
            'resource' => $receipt->toApiArray(includeItems: true),
        ]);
    }

    private function lookupStockOperation(
        string $operation,
        string $idempotencyKey,
        User $actor,
        int $windowDays,
        \DateTimeInterface $cutoff,
    ): JsonResponse {
        $opType = match ($operation) {
            'inventory.mark_unsellable' => StockOperation::TYPE_MARK_UNSELLABLE,
            'inventory.receive_unsellable' => StockOperation::TYPE_RECEIVE_UNSELLABLE,
            'inventory.restore_sellable' => StockOperation::TYPE_RESTORE_SELLABLE,
            'inventory.write_off_unsellable' => StockOperation::TYPE_WRITE_OFF_UNSELLABLE,
            default => StockOperation::TYPE_STOCK_ADJUSTMENT,
        };

        $stockOp = StockOperation::query()
            ->with(['product', 'actor', 'movements'])
            ->where('operation_type', $opType)
            ->where('actor_id', $actor->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($stockOp === null) {
            return $this->unknownResponse($operation, $idempotencyKey, $windowDays);
        }

        if ($stockOp->created_at !== null && $stockOp->created_at->lt($cutoff)) {
            return $this->expiredResponse($operation, $idempotencyKey, $windowDays, $stockOp->created_at);
        }

        return ApiResponse::success([
            'operation' => $operation,
            'idempotency_key' => $idempotencyKey,
            'recovery_status' => 'succeeded',
            'found' => true,
            'safe_to_retry_same_key' => true,
            'safe_to_assume_not_processed' => false,
            'recovery_window_days' => $windowDays,
            'recorded_at' => $stockOp->created_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
            'resource_type' => 'stock_operation',
            'resource_id' => $stockOp->id,
            'resource' => $stockOp->toApiArray(includeMovements: true),
        ]);
    }

    private function lookupIdempotencyKey(
        string $operation,
        string $idempotencyKey,
        User $actor,
        int $windowDays,
        \DateTimeInterface $cutoff,
    ): JsonResponse {
        $record = IdempotencyKey::query()
            ->where('actor_id', $actor->id)
            ->where('operation', $operation)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($record === null) {
            return $this->unknownResponse($operation, $idempotencyKey, $windowDays);
        }

        if ($record->created_at !== null && $record->created_at->lt($cutoff)) {
            return $this->expiredResponse($operation, $idempotencyKey, $windowDays, $record->created_at);
        }

        $includeCost = $actor->isAdministrator();
        $resourcePayload = $this->loadSanitizedResource($record, $actor, $includeCost);

        if ($resourcePayload === null) {
            return ApiResponse::success([
                'operation' => $operation,
                'idempotency_key' => $idempotencyKey,
                'recovery_status' => 'resource_deleted',
                'found' => true,
                'safe_to_retry_same_key' => false,
                'safe_to_assume_not_processed' => false,
                'recovery_window_days' => $windowDays,
                'recorded_at' => $record->created_at?->toIso8601String(),
                'server_time' => now()->toIso8601String(),
                'resource_type' => $record->resource_type,
                'resource_id' => (int) $record->resource_id,
                'resource' => null,
                'message' => 'Resource hasil operasi sebelumnya telah dihapus permanen.',
            ]);
        }

        return ApiResponse::success([
            'operation' => $operation,
            'idempotency_key' => $idempotencyKey,
            'recovery_status' => 'succeeded',
            'found' => true,
            'safe_to_retry_same_key' => true,
            'safe_to_assume_not_processed' => false,
            'recovery_window_days' => $windowDays,
            'recorded_at' => $record->created_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
            'resource_type' => $record->resource_type,
            'resource_id' => (int) $record->resource_id,
            'resource' => $resourcePayload,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadSanitizedResource(IdempotencyKey $record, User $actor, bool $includeCost): ?array
    {
        return match ($record->resource_type) {
            'product' => ($product = Product::query()->find((int) $record->resource_id))
                ? $product->toAdminInventoryArray()
                : null,
            'order' => ($order = Order::query()->with(['owner', 'items', 'sale'])->find((int) $record->resource_id))
                ? (($actor->isSales() && (int) $order->owner_id !== (int) $actor->id) ? null : $order->toApiArray(includeItems: true))
                : null,
            'sale' => ($sale = Sale::query()->with(['salesOwner', 'finalizer', 'items'])->find((int) $record->resource_id))
                ? (($actor->isSales() && (int) $sale->sales_owner_id !== (int) $actor->id) ? null : $sale->toApiArray($includeCost, includeItems: true))
                : null,
            'sales_return' => ($ret = SalesReturn::query()->with(['sale', 'salesOwner', 'creator', 'items', 'refund.recorder', 'inspections.items'])->find((int) $record->resource_id))
                ? (($actor->isSales() && (int) $ret->sales_owner_id !== (int) $actor->id) ? null : $ret->toApiArray($includeCost, includeDetails: true))
                : null,
            default => null,
        };
    }

    private function unknownResponse(string $operation, string $idempotencyKey, int $windowDays): JsonResponse
    {
        return ApiResponse::success([
            'operation' => $operation,
            'idempotency_key' => $idempotencyKey,
            'recovery_status' => 'unknown',
            'found' => false,
            'safe_to_retry_same_key' => true,
            'safe_to_assume_not_processed' => false,
            'recovery_window_days' => $windowDays,
            'recorded_at' => null,
            'server_time' => now()->toIso8601String(),
            'resource_type' => null,
            'resource_id' => null,
            'resource' => null,
            'message' => 'Riwayat operasi tidak ditemukan. Kondisi ini tidak membuktikan permintaan belum diproses. Periksa daftar data terkait atau ulangi dengan idempotency_key dan payload yang sama.',
        ]);
    }

    private function expiredResponse(
        string $operation,
        string $idempotencyKey,
        int $windowDays,
        \DateTimeInterface $recordedAt,
    ): JsonResponse {
        return ApiResponse::success([
            'operation' => $operation,
            'idempotency_key' => $idempotencyKey,
            'recovery_status' => 'expired',
            'found' => true,
            'safe_to_retry_same_key' => false,
            'safe_to_assume_not_processed' => false,
            'recovery_window_days' => $windowDays,
            'recorded_at' => $recordedAt->format(\DateTimeInterface::ATOM),
            'server_time' => now()->toIso8601String(),
            'resource_type' => null,
            'resource_id' => null,
            'resource' => null,
            'message' => 'Jendela pemulihan idempotency key telah kedaluwarsa. Periksa data terbaru sebelum melakukan tindakan apa pun.',
        ]);
    }
}

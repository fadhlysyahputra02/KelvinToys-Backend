<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Services\StockOperationService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockOperationController extends Controller
{
    public function __construct(
        private readonly StockOperationService $operationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'operation_type' => ['nullable', 'string', Rule::in(StockOperation::ALL_TYPES)],
            'stock_bucket' => ['nullable', 'string', Rule::in([StockMovement::BUCKET_SELLABLE, StockMovement::BUCKET_UNSELLABLE])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = StockOperation::query()
            ->with(['product', 'actor'])
            ->orderByDesc('posted_at')
            ->orderByDesc('id');

        if (! empty($validated['product_id'])) {
            $query->where('product_id', (int) $validated['product_id']);
        }

        if (! empty($validated['operation_type'])) {
            $query->where('operation_type', $validated['operation_type']);
        }

        if (! empty($validated['stock_bucket'])) {
            $query->where('stock_bucket', $validated['stock_bucket']);
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'posted_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(
                fn (StockOperation $op): array => $op->toApiArray()
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $operation = StockOperation::query()
            ->with(['product', 'actor', 'movements.product', 'movements.actor'])
            ->findOrFail($id);

        return ApiResponse::success([
            'operation' => $operation->toApiArray(includeMovements: true),
        ]);
    }

    public function markUnsellable(Request $request): JsonResponse
    {
        return $this->handleConditionOperation($request, StockOperation::TYPE_MARK_UNSELLABLE);
    }

    public function receiveUnsellable(Request $request): JsonResponse
    {
        return $this->handleConditionOperation($request, StockOperation::TYPE_RECEIVE_UNSELLABLE);
    }

    public function restoreSellable(Request $request): JsonResponse
    {
        return $this->handleConditionOperation($request, StockOperation::TYPE_RESTORE_SELLABLE);
    }

    public function writeOffUnsellable(Request $request): JsonResponse
    {
        return $this->handleConditionOperation($request, StockOperation::TYPE_WRITE_OFF_UNSELLABLE);
    }

    public function adjust(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'product_id' => ['required', 'integer', 'min:1'],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
            'stock_bucket' => ['required', 'string', Rule::in([StockMovement::BUCKET_SELLABLE, StockMovement::BUCKET_UNSELLABLE])],
            'counted_physical_qty' => ['required', 'integer', 'min:0', 'max:100000000'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'expected_system_balance' => ['required', 'integer', 'min:0', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'correction_of_operation_id' => ['nullable', 'integer', 'min:1', Rule::exists('stock_operations', 'id')->where('store_id', $request->user()->store_id)],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->operationService->executeAdjustment(
            idempotencyKey: trim($validated['idempotency_key']),
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOperationResult($result);
    }

    private function handleConditionOperation(Request $request, string $operationType): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'product_id' => ['required', 'integer', 'min:1'],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
            'input_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'input_unit' => ['required', 'string', Rule::in([StockReceiptItem::UNIT_PCS, StockReceiptItem::UNIT_BOX])],
            'expected_pieces_per_box' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'correction_of_operation_id' => ['nullable', 'integer', 'min:1', Rule::exists('stock_operations', 'id')->where('store_id', $request->user()->store_id)],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->operationService->executeConditionOperation(
            operationType: $operationType,
            idempotencyKey: trim($validated['idempotency_key']),
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOperationResult($result);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respondOperationResult(array $result): JsonResponse
    {
        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error(
                $err['code'],
                $err['message'],
                $err['status'],
                $err['details'],
            );
        }

        /** @var StockOperation $operation */
        $operation = $result['operation'];
        /** @var Product|null $product */
        $product = $result['product'];
        $isReplay = (bool) ($result['idempotent_replay'] ?? false);

        return ApiResponse::success([
            'operation' => $operation->toApiArray(includeMovements: true),
            'product' => $product?->toAdminInventoryArray(),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

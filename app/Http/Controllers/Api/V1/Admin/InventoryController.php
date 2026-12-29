<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Services\StockReceiptService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(
        private readonly StockReceiptService $receiptService,
    ) {
    }

    public function initialStock(Request $request): JsonResponse
    {
        return $this->handleReceiptPost($request, StockReceipt::TYPE_INITIAL_STOCK);
    }

    public function restock(Request $request): JsonResponse
    {
        return $this->handleReceiptPost($request, StockReceipt::TYPE_RESTOCK);
    }

    public function receipts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'type' => ['nullable', 'string', Rule::in([StockReceipt::TYPE_INITIAL_STOCK, StockReceipt::TYPE_RESTOCK])],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = StockReceipt::query()
            ->with('creator')
            ->orderByDesc('posted_at')
            ->orderByDesc('id');

        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (! empty($validated['product_id'])) {
            $productId = (int) $validated['product_id'];
            $query->whereHas('items', fn ($q) => $q->where('product_id', $productId));
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'posted_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(
                fn (StockReceipt $receipt): array => $receipt->toApiArray()
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function showReceipt(int $id): JsonResponse
    {
        $receipt = StockReceipt::query()
            ->with(['creator', 'items.product'])
            ->findOrFail($id);

        return ApiResponse::success([
            'receipt' => $receipt->toApiArray(includeItems: true),
        ]);
    }

    private function handleReceiptPost(Request $request, string $type): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'notes' => ['nullable', 'string', 'max:500'],
            'acknowledge_zero_cost' => ['nullable', 'boolean'],
            'acknowledge_below_cost' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.input_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.input_unit' => ['required', 'string', Rule::in([StockReceiptItem::UNIT_PCS, StockReceiptItem::UNIT_BOX])],
            'items.*.expected_pieces_per_box' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost_piece' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'items.*.set_as_latest_cost' => ['nullable', 'boolean'],
            'items.*.stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->receiptService->post(
            type: $type,
            idempotencyKey: trim($validated['idempotency_key']),
            items: $validated['items'],
            notes: $validated['notes'] ?? null,
            acknowledgeZeroCost: $request->boolean('acknowledge_zero_cost'),
            acknowledgeBelowCost: $request->boolean('acknowledge_below_cost'),
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error(
                $err['code'],
                $err['message'],
                $err['status'],
                $err['details'],
            );
        }

        /** @var StockReceipt $receipt */
        $receipt = $result['receipt'];
        $isReplay = (bool) ($result['idempotent_replay'] ?? false);

        return ApiResponse::success([
            'receipt' => $receipt->toApiArray(includeItems: true),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

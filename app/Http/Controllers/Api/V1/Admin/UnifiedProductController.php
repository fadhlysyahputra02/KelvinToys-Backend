<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Services\UnifiedProductService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnifiedProductController extends Controller
{
    public function __construct(
        private readonly UnifiedProductService $unifiedProductService,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('item_code') && is_string($request->input('item_code'))) {
            $request->merge([
                'item_code' => Product::normalizeItemCode($request->input('item_code')),
            ]);
        }

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'item_code' => ['required', 'string', 'min:1', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'pieces_per_box' => ['required', 'integer', 'min:1', 'max:1000000'],
            'selling_price_piece' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'selling_price_box' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'is_active' => ['nullable', 'boolean'],
            'latest_cost_piece' => [
                'nullable',
                'required_with:initial_stock',
                'numeric',
                'min:0',
                'max:999999999999.99',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'initial_stock' => ['nullable', 'array'],
            'initial_stock.input_quantity' => ['required_with:initial_stock', 'integer', 'min:1', 'max:1000000'],
            'initial_stock.input_unit' => [
                'required_with:initial_stock',
                'string',
                Rule::in([StockReceiptItem::UNIT_PCS, StockReceiptItem::UNIT_BOX]),
            ],
            'initial_stock.notes' => ['nullable', 'string', 'max:500'],
            'acknowledge_similar_name' => ['nullable', 'boolean'],
            'acknowledge_zero_cost' => ['nullable', 'boolean'],
            'acknowledge_below_cost' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->unifiedProductService->create(
            idempotencyKey: trim($validated['idempotency_key']),
            data: $validated,
            acknowledgeSimilarName: $request->boolean('acknowledge_similar_name'),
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

        /** @var Product $product */
        $product = $result['product'];
        /** @var StockReceipt|null $receipt */
        $receipt = $result['receipt'];
        $isReplay = (bool) ($result['idempotent_replay'] ?? false);

        return ApiResponse::success([
            'product' => $product->toAdminInventoryArray(),
            'receipt' => $receipt?->toApiArray(includeItems: true),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

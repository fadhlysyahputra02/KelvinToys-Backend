<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\User;
use App\Services\FinalizationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderFinalizeController extends Controller
{
    public function __construct(
        private readonly FinalizationService $finalizationService,
    ) {
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'discounts' => ['nullable', 'array'],
            'discounts.*.order_item_id' => ['required', 'integer', 'min:1'],
            'discounts.*.discount_amount' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);

        $result = $this->finalizationService->preview($id, $validated['discounts'] ?? []);

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        return ApiResponse::success([
            'preview' => $result['preview'],
        ]);
    }

    public function finalize(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'preview_fingerprint' => ['required', 'string', 'size:64'],
            'discounts' => ['nullable', 'array'],
            'discounts.*.order_item_id' => ['required', 'integer', 'min:1'],
            'discounts.*.discount_amount' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'acknowledge_below_cost' => ['nullable', 'boolean'],
            'payment' => ['required', 'array'],
            'payment.transfer_amount' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'payment.cash_tendered' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'payment.transfer_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->finalizationService->finalize(
            orderId: $id,
            idempotencyKey: trim($validated['idempotency_key']),
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var Sale $sale */
        $sale = $result['sale'];
        $isReplay = (bool) $result['idempotent_replay'];

        return ApiResponse::success([
            'sale' => $sale->toApiArray(includeCost: true, includeItems: true),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

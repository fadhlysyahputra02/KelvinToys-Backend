<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\OrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {
    }

    public function revise(Request $request, int $id): JsonResponse
    {
        $maxItems = max(1, (int) config('orders.max_items', 100));

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', "max:{$maxItems}"],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.input_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.input_unit' => ['required', 'string', Rule::in([OrderItem::UNIT_PCS, OrderItem::UNIT_BOX])],
            'items.*.expected_pieces_per_box' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'items.*.expected_unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->reviseConfirmed(
            orderId: $id,
            idempotencyKey: trim($validated['idempotency_key']),
            expectedVersion: (int) $validated['version'],
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOrderResult($result);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->cancel(
            orderId: $id,
            idempotencyKey: trim($validated['idempotency_key']),
            expectedVersion: (int) $validated['version'],
            reason: $validated['reason'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOrderResult($result);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->deleteDraft(
            orderId: $id,
            actor: $actor,
            asAdmin: true,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        return ApiResponse::success([
            'deleted' => true,
            'order_id' => $result['order_id'],
            'order_number' => $result['order_number'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respondOrderResult(array $result): JsonResponse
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

        /** @var Order $order */
        $order = $result['order'];

        return ApiResponse::success([
            'order' => $order->toApiArray(includeItems: true),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
        ]);
    }
}

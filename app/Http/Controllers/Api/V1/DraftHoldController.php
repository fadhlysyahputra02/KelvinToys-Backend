<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\DraftHoldService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DraftHoldController extends Controller
{
    public function __construct(
        private readonly DraftHoldService $holdService,
    ) {
    }

    public function setHoldLine(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'version' => ['required', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', 'min:1'],
            'input_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'input_unit' => ['required', 'string', Rule::in([OrderItem::UNIT_PCS, OrderItem::UNIT_BOX])],
            'expected_pieces_per_box' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expected_unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->holdService->setHoldLine(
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

        /** @var Order $order */
        $order = $result['order'];

        return ApiResponse::success([
            'order' => $order->toApiArray(includeItems: true),
            'hold' => $result['hold'],
            'max_available_pieces' => $result['max_available_pieces'] ?? null,
            'server_time' => $result['server_time'],
            'idempotent_replay' => (bool) $result['idempotent_replay'],
        ]);
    }

    public function heartbeat(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->holdService->heartbeat($id, $actor);

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        return ApiResponse::success($result);
    }

    public function release(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'hold_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->holdService->releaseHolds(
            orderId: $id,
            expectedHoldRevision: isset($validated['hold_revision']) ? (int) $validated['hold_revision'] : null,
            actor: $actor,
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var Order $order */
        $order = $result['order'];

        return ApiResponse::success([
            'order' => $order->toApiArray(includeItems: true),
            'released_count' => $result['released_count'],
            'server_time' => $result['server_time'],
        ]);
    }

    public function reacquire(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->holdService->reacquireHolds(
            orderId: $id,
            idempotencyKey: trim($validated['idempotency_key']),
            expectedVersion: (int) $validated['version'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var Order $order */
        $order = $result['order'];

        return ApiResponse::success([
            'order' => $order->toApiArray(includeItems: true),
            'holds' => $result['holds'],
            'expires_at' => $result['expires_at'],
            'server_time' => $result['server_time'],
            'idempotent_replay' => (bool) $result['idempotent_replay'],
        ]);
    }
}

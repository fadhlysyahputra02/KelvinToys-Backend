<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\OrderService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', Rule::in([Order::STATUS_DRAFT, Order::STATUS_CONFIRMED, Order::STATUS_CANCELLED, Order::STATUS_FINALIZED])],
            'owner_id' => ['nullable', 'integer', 'min:1'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = Order::query()
            ->with('owner')
            ->orderByDesc('id');

        if ($user->isSales()) {
            $query->where('owner_id', $user->id);
        } elseif (! empty($validated['owner_id'])) {
            $query->where('owner_id', (int) $validated['owner_id']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['customer_id'])) {
            $query->where('customer_id', (int) $validated['customer_id']);
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('order_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name_snapshot', 'like', "%{$escaped}%");
            });
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'created_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(
                fn (Order $order): array => $order->toApiArray()
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $order = Order::query()->with(['owner', 'items.stockAllocations.stockLocation', 'sale:id,order_id'])->findOrFail($id);

        if ($user->isSales() && (int) $order->owner_id !== (int) $user->id) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki hak akses untuk melihat pesanan sales lain.',
                403,
            );
        }

        return ApiResponse::success([
            'order' => $order->toApiArray(includeItems: true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $maxItems = max(1, (int) config('orders.max_items', 100));

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'owner_id' => ['prohibited'],
            'role' => ['prohibited'],
            'status' => ['prohibited'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array', "max:{$maxItems}"],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.input_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.input_unit' => ['required', 'string', Rule::in([OrderItem::UNIT_PCS, OrderItem::UNIT_BOX])],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->createDraft(
            idempotencyKey: trim($validated['idempotency_key']),
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOrderResult($result, createdStatus: 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $maxItems = max(1, (int) config('orders.max_items', 100));

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'owner_id' => ['prohibited'],
            'role' => ['prohibited'],
            'status' => ['prohibited'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array', "max:{$maxItems}"],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.input_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.input_unit' => ['required', 'string', Rule::in([OrderItem::UNIT_PCS, OrderItem::UNIT_BOX])],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->updateDraft(
            orderId: $id,
            expectedVersion: (int) $validated['version'],
            data: $validated,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOrderResult($result, createdStatus: 200);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->confirm(
            orderId: $id,
            idempotencyKey: trim($validated['idempotency_key']),
            expectedVersion: (int) $validated['version'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respondOrderResult($result, createdStatus: 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->orderService->deleteDraft(
            orderId: $id,
            actor: $actor,
            asAdmin: false,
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
    private function respondOrderResult(array $result, int $createdStatus): JsonResponse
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
        $payload = [
            'order' => $order->toApiArray(includeItems: true),
        ];

        $isReplay = false;
        if (array_key_exists('idempotent_replay', $result)) {
            $isReplay = (bool) $result['idempotent_replay'];
            $payload['idempotent_replay'] = $isReplay;
        }

        return ApiResponse::success($payload, $isReplay ? 200 : $createdStatus);
    }
}

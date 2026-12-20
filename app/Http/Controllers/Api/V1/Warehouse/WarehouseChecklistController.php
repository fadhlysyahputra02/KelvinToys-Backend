<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Services\WarehouseChecklistService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Checklist gudang. Daftar/detail boleh dilihat gudang dan admin
 * (admin memantau status); centang/selesai/buka lagi hanya gudang
 * (ditegakkan middleware role pada route mutasi).
 */
class WarehouseChecklistController extends Controller
{
    public function __construct(
        private readonly WarehouseChecklistService $checklists,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(['pending', 'completed', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $status = $validated['status'] ?? 'pending';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = Order::query()
            ->with(['owner', 'sale:id,order_id,sale_number'])
            ->whereIn('status', WarehouseChecklistService::ELIGIBLE_ORDER_STATUSES);

        if ($status === 'pending') {
            $query->whereDoesntHave('warehouseChecklist', function ($q): void {
                $q->where('status', WarehouseChecklist::STATUS_COMPLETED);
            });
        } elseif ($status === 'completed') {
            $query->whereHas('warehouseChecklist', function ($q): void {
                $q->where('status', WarehouseChecklist::STATUS_COMPLETED);
            });
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('order_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name_snapshot', 'like', "%{$escaped}%");
            });
        }

        // Pekerjaan pending: yang paling lama menunggu dikerjakan dulu.
        if ($status === 'pending') {
            $query->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }

        $paginator = $query->paginate($perPage);

        // Selaraskan snapshot halaman ini agar progres selalu cocok
        // dengan item pesanan terkini (termasuk setelah revisi admin).
        $items = collect($paginator->items())->map(function (Order $order) use ($actor): array {
            $checklist = $this->checklists->ensureForOrder($order, $actor);
            $checklist?->loadCount([
                'items',
                'items as checked_items_count' => fn ($q) => $q->where('is_checked', true),
            ]);

            return $this->checklists->summaryArray($order, $checklist);
        })->all();

        return ApiResponse::success([
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $orderId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $order = Order::query()->with(['owner', 'sale:id,order_id,sale_number'])->find($orderId);
        if ($order === null) {
            return ApiResponse::error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
        }
        if (! WarehouseChecklistService::isEligible($order)) {
            return ApiResponse::error(
                'ORDER_NOT_ELIGIBLE',
                'Checklist gudang hanya untuk pesanan terkonfirmasi atau final/lunas.',
                422,
                ['order_status' => $order->status],
            );
        }

        $checklist = $this->checklists->ensureForOrder($order, $actor);

        return ApiResponse::success([
            'checklist_detail' => $this->checklists->detailArray($order, $checklist),
        ]);
    }

    public function updateItem(Request $request, int $orderId, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'is_checked' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->checklists->setItemChecked(
            orderId: $orderId,
            itemId: $itemId,
            isChecked: (bool) $validated['is_checked'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result);
    }

    public function complete(Request $request, int $orderId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->checklists->complete(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result);
    }

    public function reopen(Request $request, int $orderId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->checklists->reopen(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(array $result): JsonResponse
    {
        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var Order $order */
        $order = $result['order'];
        /** @var WarehouseChecklist $checklist */
        $checklist = $result['checklist'];

        return ApiResponse::success([
            'checklist_detail' => $this->checklists->detailArray($order, $checklist),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
        ]);
    }
}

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
 * Checklist gudang per lokasi ambil. Daftar/detail: warehouse hanya
 * lokasi store, admin_gudang hanya gudang luarnya, admin memantau
 * semua lokasi. Centang/selesai/buka lagi hanya gudang lokasi terkait.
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
            'page' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(['pending', 'completed', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $status = $validated['status'] ?? 'pending';
        $perPage = (int) ($validated['per_page'] ?? 25);
        $page = (int) ($validated['page'] ?? 1);

        $query = Order::query()
            ->with(['owner', 'sale:id,order_id,sale_number'])
            ->whereIn('status', WarehouseChecklistService::ELIGIBLE_ORDER_STATUSES);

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

        // Status checklist dihitung dari lokasi yang terlihat aktor
        // (warehouse = store, admin_gudang = gudang luarnya, admin =
        // semua lokasi), jadi penyaringan dilakukan setelah snapshot
        // checklist tiap pesanan diselaraskan.
        $summaries = $query->get()
            ->map(function (Order $order) use ($actor): ?array {
                $checklists = $this->checklists->ensureForOrder($order, $actor);
                if ($checklists->isEmpty()) {
                    return null;
                }

                return $this->checklists->summaryArray($order, $checklists);
            })
            ->filter()
            ->filter(function (array $summary) use ($status): bool {
                if ($status === 'all') {
                    return true;
                }
                $completed = $summary['checklist']['status'] === WarehouseChecklist::STATUS_COMPLETED;

                return $status === 'completed' ? $completed : ! $completed;
            })
            ->values();

        $total = $summaries->count();
        $items = $summaries->forPage($page, $perPage)->values()->all();

        return ApiResponse::success([
            'items' => $items,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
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

        $checklists = $this->checklists->ensureForOrder($order, $actor);
        if ($checklists->isEmpty()) {
            return ApiResponse::error(
                'NOT_FOUND',
                'Pesanan tidak memiliki checklist di lokasi gudang Anda.',
                404,
            );
        }

        return ApiResponse::success([
            'checklist_detail' => $this->checklists->detailArray($order, $checklists),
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
        $validated = $request->validate([
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->checklists->complete(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            stockLocationId: isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null,
        );

        return $this->respond($result);
    }

    public function reopen(Request $request, int $orderId): JsonResponse
    {
        $validated = $request->validate([
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->checklists->reopen(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            stockLocationId: isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null,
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

        return ApiResponse::success([
            'checklist_detail' => $this->checklists->detailArray($order, $result['checklists']),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
        ]);
    }
}

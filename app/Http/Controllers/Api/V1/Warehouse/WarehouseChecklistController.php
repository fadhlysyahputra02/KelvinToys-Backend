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
 * Checklist pengambilan per lokasi ambil. Admin utama boleh melihat
 * dan mencentang/menyelesaikan/membuka checklist setiap sales order
 * di semua lokasi; admin_gudang hanya gudang luar yang ditugaskan
 * kepadanya (belum terikat ditolak 403 sampai admin utama
 * menugaskan). Role gudang lama (warehouse) sudah dihapus.
 *
 * Menyelesaikan checklist lokasi mengurangi stok fisik lokasi itu
 * tepat sekali (lihat stock_deduction pada response); hasil centang
 * admin_gudang tersinkron ke payload admin utama yang sama dan
 * disiarkan realtime (channel store.{id}.checklists.updates,
 * event warehouse_checklist.changed).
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
        if ($guard = $this->unboundGuard($actor)) {
            return $guard;
        }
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

                return $this->checklists->summaryArray($order, $checklists, $actor);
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
        if ($guard = $this->unboundGuard($actor)) {
            return $guard;
        }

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
            'checklist_detail' => $this->checklists->detailArray($order, $checklists, $actor),
        ]);
    }

    public function updateItem(Request $request, int $orderId, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'is_checked' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        if ($guard = $this->unboundGuard($actor)) {
            return $guard;
        }

        $result = $this->checklists->setItemChecked(
            orderId: $orderId,
            itemId: $itemId,
            isChecked: (bool) $validated['is_checked'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result, $actor);
    }

    public function complete(Request $request, int $orderId): JsonResponse
    {
        $validated = $request->validate([
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        if ($guard = $this->unboundGuard($actor)) {
            return $guard;
        }

        $result = $this->checklists->complete(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            stockLocationId: isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null,
        );

        return $this->respond($result, $actor);
    }

    public function reopen(Request $request, int $orderId): JsonResponse
    {
        $validated = $request->validate([
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        if ($guard = $this->unboundGuard($actor)) {
            return $guard;
        }

        $result = $this->checklists->reopen(
            orderId: $orderId,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            stockLocationId: isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null,
        );

        return $this->respond($result, $actor);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function unboundGuard(User $actor): ?JsonResponse
    {
        if (! $this->checklists->isUnboundAdminGudang($actor)) {
            return null;
        }

        return ApiResponse::error(
            'ADMIN_GUDANG_LOCATION_REQUIRED',
            'Akun admin gudang belum terikat gudang luar. Hubungi admin utama toko untuk penugasan sebelum checklist.',
            403,
        );
    }

    private function respond(array $result, User $actor): JsonResponse
    {
        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var Order $order */
        $order = $result['order'];

        $payload = [
            'checklist_detail' => $this->checklists->detailArray($order, $result['checklists'], $actor),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
        ];
        if (isset($result['stock_deduction'])) {
            $payload['stock_deduction'] = $result['stock_deduction'];
        }

        return ApiResponse::success($payload);
    }
}

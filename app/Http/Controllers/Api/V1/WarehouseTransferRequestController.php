<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WarehouseTransferRequest;
use App\Services\WarehouseTransferRequestService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Permintaan pindah stok gudang luar -> store.
 *
 * Kontrak API (frontend):
 * - POST /api/v1/warehouse-transfer-requests (akses admin_gudang):
 *   body product_id, quantity_pieces, reason?; gudang asal
 *   ditentukan server dari ikatan admin_gudang, tujuan lokasi
 *   store. Stok belum bergerak. 201 data = permintaan
 *   {id, product_id, product_name, product_code,
 *   from_stock_location_id, from_location_name,
 *   to_stock_location_id, to_location_name, quantity_pieces,
 *   reason, status, requested_by{id,name,username},
 *   reviewed_by, reviewed_at, created_at} (juga tersedia sebagai
 *   data.request). Melebihi stok tersedia asal: 422
 *   INSUFFICIENT_AVAILABLE_STOCK.
 * - GET /api/v1/warehouse-transfer-requests?status=pending|approved|rejected
 *   (admin_gudang: permintaan gudang luar tugasnya; admin utama:
 *   semua permintaan tokonya). data = array permintaan bentuk sama.
 * - POST /api/v1/admin/warehouse-transfer-requests/{id}/approve
 *   (admin utama saja): stok bergerak atomik gudang luar -> store,
 *   total tetap, status approved. Stok tersedia tidak lagi cukup:
 *   422 INSUFFICIENT_AVAILABLE_STOCK dan tetap pending. Sudah
 *   ditinjau: 422 WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING.
 * - POST /api/v1/admin/warehouse-transfer-requests/{id}/reject
 *   (admin utama saja): body reason?; stok tidak bergerak, status
 *   rejected, tercatat riwayat/audit. Sudah ditinjau: 422 sama.
 *
 * Transfer langsung dua arah admin utama yang lama
 * (POST /api/v1/admin/inventory/transfers) tidak berubah.
 */
class WarehouseTransferRequestController extends Controller
{
    public function __construct(
        private readonly WarehouseTransferRequestService $requests,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(WarehouseTransferRequest::STATUSES)],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $query = WarehouseTransferRequest::query()
            ->with(['product', 'fromStockLocation', 'toStockLocation', 'requester', 'reviewer'])
            ->orderByDesc('id');

        if (! $actor->isAdministrator()) {
            // Admin_gudang hanya daftar gudang luar tugasnya
            // (termasuk permintaan admin gudang lain di gudang yang
            // sama); belum terikat ditolak seperti endpoint gudang
            // lainnya.
            $location = $this->requests->boundWarehouse($actor);
            if ($location === null) {
                return ApiResponse::error(
                    'ADMIN_GUDANG_LOCATION_REQUIRED',
                    'Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',
                    403,
                );
            }
            $query->where('from_stock_location_id', (int) $location->id);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return ApiResponse::success(
            $query->get()
                ->map(fn (WarehouseTransferRequest $transferRequest): array => $transferRequest->toApiArray())
                ->all()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity_pieces' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->requests->create(
            actor: $actor,
            productId: (int) $validated['product_id'],
            quantityPieces: (int) $validated['quantity_pieces'],
            reason: $validated['reason'] ?? null,
        );

        return $this->respond($result, 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->requests->approve(
            actor: $actor,
            requestId: $id,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result, 200);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->requests->reject(
            actor: $actor,
            requestId: $id,
            reason: $validated['reason'] ?? null,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result, 200);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(array $result, int $status): JsonResponse
    {
        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var WarehouseTransferRequest $transferRequest */
        $transferRequest = $result['request'];
        $payload = $transferRequest->toApiArray();

        // data adalah permintaan itu sendiri; data.request salinan
        // yang sama untuk pemanggil yang membaca bentuk bersarang.
        return ApiResponse::success(array_merge($payload, ['request' => $payload]), $status);
    }
}

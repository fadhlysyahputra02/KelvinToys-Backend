<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\StockTransferService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Transfer stok dua arah lokasi store <-> gudang luar oleh admin
 * utama. Atomik, tidak melebihi stok tersedia lokasi asal (fisik -
 * reservasi - hold), total agregat tetap, tercatat di
 * stock_transfers + stock_movements (transfer_out/transfer_in).
 *
 * Kontrak POST /api/v1/admin/inventory/transfers:
 * - product_id, quantity_pieces (>0), reason wajib,
 *   idempotency_key? seperti sebelumnya;
 * - to_stock_location_id tetap field gudang lama: id GUDANG LUAR
 *   aktif milik toko sendiri yang terlibat;
 * - direction? store_to_warehouse (default bila absen, perilaku
 *   lama: store -> gudang luar) atau warehouse_to_store (gudang
 *   luar -> store, tarik/turunkan stok).
 * Respons transfer memuat direction + from/to_stock_location_id
 * sesuai arah sebenarnya.
 */
class StockTransferController extends Controller
{
    public function __construct(
        private readonly StockTransferService $transfers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'to_stock_location_id' => ['nullable', 'integer', 'min:1'],
            'direction' => ['nullable', 'string', Rule::in(StockTransfer::DIRECTIONS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $query = StockTransfer::query()
            ->with(['product', 'fromStockLocation', 'toStockLocation', 'actor'])
            ->orderByDesc('id');

        if (! empty($validated['product_id'])) {
            $query->where('product_id', (int) $validated['product_id']);
        }
        if (! empty($validated['to_stock_location_id'])) {
            $query->where('to_stock_location_id', (int) $validated['to_stock_location_id']);
        }
        if (! empty($validated['direction'])) {
            // Arah diturunkan dari tipe lokasi asal/tujuan.
            [$fromType, $toType] = $validated['direction'] === StockTransfer::DIRECTION_WAREHOUSE_TO_STORE
                ? ['external', 'store']
                : ['store', 'external'];
            $query->whereHas('fromStockLocation', fn ($q) => $q->withoutGlobalScopes()->where('type', $fromType))
                ->whereHas('toStockLocation', fn ($q) => $q->withoutGlobalScopes()->where('type', $toType));
        }
        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'created_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 25));

        return ApiResponse::success([
            'items' => collect($paginator->items())
                ->map(fn (StockTransfer $transfer): array => $transfer->toApiArray())
                ->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'to_stock_location_id' => ['required', 'integer', 'min:1'],
            'quantity_pieces' => ['required', 'integer', 'min:1', 'max:100000000'],
            'direction' => ['nullable', 'string', Rule::in(StockTransfer::DIRECTIONS)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:128'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->transfers->transfer(
            productId: (int) $validated['product_id'],
            toStockLocationId: (int) $validated['to_stock_location_id'],
            quantityPieces: (int) $validated['quantity_pieces'],
            reason: (string) $validated['reason'],
            actor: $actor,
            idempotencyKey: isset($validated['idempotency_key'])
                ? trim((string) $validated['idempotency_key'])
                : null,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            direction: $validated['direction'] ?? StockTransfer::DIRECTION_STORE_TO_WAREHOUSE,
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        /** @var StockTransfer $transfer */
        $transfer = $result['transfer'];
        $isReplay = (bool) ($result['idempotent_replay'] ?? false);

        return ApiResponse::success([
            'transfer' => $transfer->toApiArray(),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

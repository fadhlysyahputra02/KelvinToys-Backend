<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Services\StockLocationService;
use App\Services\StockOperationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Barang untuk role gudang: hanya lihat qty dan sesuaikan qty fisik.
 *
 * Penyesuaian memakai jalur StockOperationService yang sama dengan
 * admin (operasi stock_adjustment): wajib alasan, idempotency key,
 * cek versi/saldo snapshot, tidak boleh di bawah reservasi + hold,
 * tercatat di stock_operations + stock_movements + audit log, dan
 * admin dinotifikasi. Field selain qty (nama/kode/harga/modal/status/
 * isi dus) ditolak eksplisit bila dikirim.
 */
class WarehouseProductController extends Controller
{
    public function __construct(
        private readonly StockOperationService $operationService,
        private readonly AppNotificationService $notifications,
        private readonly StockLocationService $locations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);
        $search = trim((string) ($validated['search'] ?? ''));

        $query = Product::query()
            ->where('is_active', true)
            ->withSum('activeTemporaryHolds as temp_reserved_stock', 'held_pieces');

        if ($search !== '') {
            $upperSearch = Product::normalizeItemCode($search);
            $escapedUpper = addcslashes($upperSearch, '%_\\');
            $escapedName = addcslashes($search, '%_\\');

            $query->where(function ($q) use ($escapedUpper, $escapedName): void {
                $q->where('item_code', 'like', "%{$escapedUpper}%")
                    ->orWhere('name', 'like', "%{$escapedName}%");
            });

            $query->orderByRaw(
                'CASE WHEN item_code = ? THEN 0 WHEN item_code LIKE ? THEN 1 ELSE 2 END ASC',
                [$upperSearch, "{$escapedUpper}%"],
            );
        }

        $paginator = $query->orderBy('name')->orderBy('id')->paginate($perPage);

        // Role gudang lama hanya menangani lokasi store.
        $storeLocation = $this->locations->ensureStoreLocation((int) $request->user()->store_id);

        return ApiResponse::success([
            'stock_location' => $storeLocation->toApiArray(),
            'items' => collect($paginator->items())
                ->map(fn (Product $product): array => $product->toWarehouseInventoryArray($storeLocation))
                ->all(),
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
        $product = Product::query()
            ->where('is_active', true)
            ->withSum('activeTemporaryHolds as temp_reserved_stock', 'held_pieces')
            ->findOrFail($id);

        $storeLocation = $this->locations->ensureStoreLocation((int) $request->user()->store_id);

        return ApiResponse::success([
            'stock_location' => $storeLocation->toApiArray(),
            'product' => $product->toWarehouseInventoryArray($storeLocation),
        ]);
    }

    public function adjustQty(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'stock_bucket' => ['nullable', 'string', Rule::in([StockMovement::BUCKET_SELLABLE, StockMovement::BUCKET_UNSELLABLE])],
            'counted_physical_qty' => ['required', 'integer', 'min:0', 'max:100000000'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'expected_system_balance' => ['required', 'integer', 'min:0', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            // Gudang hanya boleh mengubah qty. Field master barang lain
            // ditolak, bukan diam-diam diabaikan.
            'name' => ['prohibited'],
            'item_code' => ['prohibited'],
            'pieces_per_box' => ['prohibited'],
            'selling_price_piece' => ['prohibited'],
            'selling_price_box' => ['prohibited'],
            'latest_cost_piece' => ['prohibited'],
            'cost' => ['prohibited'],
            'is_active' => ['prohibited'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->operationService->executeAdjustment(
            idempotencyKey: trim($validated['idempotency_key']),
            data: [
                'product_id' => $id,
                // Penyesuaian gudang lama berlaku untuk qty lokasi store;
                // counted/expected adalah saldo lokasi store.
                'stock_location_id' => (int) $this->locations->ensureStoreLocation((int) $actor->store_id)->id,
                'stock_bucket' => $validated['stock_bucket'] ?? StockMovement::BUCKET_SELLABLE,
                'counted_physical_qty' => (int) $validated['counted_physical_qty'],
                'expected_version' => (int) $validated['expected_version'],
                'expected_system_balance' => (int) $validated['expected_system_balance'],
                'reason' => trim($validated['reason']),
            ],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            $err = $result['error'];

            return ApiResponse::error($err['code'], $err['message'], $err['status'], $err['details']);
        }

        $operation = $result['operation'];
        /** @var Product|null $product */
        $product = $result['product'];
        $isReplay = (bool) ($result['idempotent_replay'] ?? false);

        if (! $isReplay && ! $operation->no_op && $product !== null) {
            $bucketLabel = $operation->stock_bucket === StockMovement::BUCKET_UNSELLABLE
                ? 'tidak layak jual'
                : 'layak jual';
            $this->notifications->notifyAdmins(
                storeId: (int) $actor->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_stock.adjusted',
                title: 'Qty barang disesuaikan gudang',
                body: "{$actor->name} menyesuaikan qty {$bucketLabel} {$product->name} ({$product->item_code}) "
                    ."dari {$operation->system_balance_before} menjadi {$operation->system_balance_after} pcs. "
                    ."Alasan: {$operation->reason}",
                targetType: 'product',
                targetId: (int) $product->id,
                targetPath: "/admin/barang/{$product->id}",
                dedupeKey: "warehouse_stock_adjustment:{$operation->id}",
            );
        }

        return ApiResponse::success([
            'operation' => $operation->toApiArray(includeMovements: true),
            'product' => $product?->toWarehouseInventoryArray(
                $this->locations->ensureStoreLocation((int) $actor->store_id)
            ),
            'idempotent_replay' => $isReplay,
        ], $isReplay ? 200 : 201);
    }
}

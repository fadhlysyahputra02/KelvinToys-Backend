<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\OrderItemStockAllocation;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Services\StockLocationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pengelolaan lokasi stok oleh admin utama satu store: lokasi bawaan
 * store (tidak bisa dihapus/dinonaktifkan) + gudang luar (external,
 * boleh lebih dari satu).
 */
class StockLocationController extends Controller
{
    public function __construct(
        private readonly StockLocationService $locations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $this->locations->ensureStoreLocation((int) $actor->store_id);

        $items = $this->locations->locationsForStore((int) $actor->store_id)
            ->map(fn (StockLocation $location): array => $this->present($location))
            ->all();

        return ApiResponse::success(['items' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:255'],
            // Lokasi baru dari API selalu gudang luar; lokasi store
            // hanya satu dan dibuat otomatis per store.
            'type' => ['nullable', 'string', Rule::in([StockLocation::TYPE_EXTERNAL])],
            'is_active' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $name = trim($validated['name']);

        if (mb_strtolower($name) === 'store') {
            return ApiResponse::error(
                'STOCK_LOCATION_NAME_RESERVED',
                'Nama "Store" dipakai lokasi bawaan toko. Pilih nama gudang luar lain.',
                422,
            );
        }

        $duplicate = StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->where('type', StockLocation::TYPE_EXTERNAL)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($duplicate) {
            return ApiResponse::error(
                'STOCK_LOCATION_NAME_TAKEN',
                "Gudang luar bernama \"{$name}\" sudah ada di toko ini.",
                422,
            );
        }

        $location = DB::transaction(function () use ($validated, $actor, $name, $request): StockLocation {
            $this->locations->ensureStoreLocation((int) $actor->store_id);

            $location = StockLocation::withoutGlobalScopes()->create([
                'store_id' => (int) $actor->store_id,
                'type' => StockLocation::TYPE_EXTERNAL,
                'name' => $name,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            ]);

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'stock_location',
                'entity_id' => $location->id,
                'action' => 'stock_location.created',
                'changes' => ['after' => $location->toApiArray()],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $location;
        });

        return ApiResponse::success([
            'stock_location' => $this->present($location),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:1', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'type' => ['prohibited'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $location = StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->find($id);
        if ($location === null) {
            return ApiResponse::error('NOT_FOUND', 'Lokasi stok tidak ditemukan.', 404);
        }

        if ($location->isStore() && array_key_exists('is_active', $validated) && ! $validated['is_active']) {
            return ApiResponse::error(
                'STORE_LOCATION_CANNOT_DEACTIVATE',
                'Lokasi bawaan Store tidak bisa dinonaktifkan.',
                422,
            );
        }

        if (! empty($validated['name'])) {
            $name = trim($validated['name']);
            if ($location->isExternal() && mb_strtolower($name) === 'store') {
                return ApiResponse::error(
                    'STOCK_LOCATION_NAME_RESERVED',
                    'Nama "Store" dipakai lokasi bawaan toko. Pilih nama gudang luar lain.',
                    422,
                );
            }
            $duplicate = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->where('type', $location->type)
                ->where('id', '!=', $location->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();
            if ($duplicate) {
                return ApiResponse::error(
                    'STOCK_LOCATION_NAME_TAKEN',
                    "Lokasi bernama \"{$name}\" sudah ada di toko ini.",
                    422,
                );
            }
        }

        DB::transaction(function () use ($location, $validated, $actor, $request): void {
            $before = $location->toApiArray();
            if (! empty($validated['name'])) {
                $location->name = trim($validated['name']);
            }
            if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
                $location->is_active = (bool) $validated['is_active'];
            }
            $location->save();

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'stock_location',
                'entity_id' => $location->id,
                'action' => 'stock_location.updated',
                'changes' => ['before' => $before, 'after' => $location->toApiArray()],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return ApiResponse::success([
            'stock_location' => $this->present($location->refresh()),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $actor, $request): array {
            $location = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->lockForUpdate()
                ->find($id);
            if ($location === null) {
                return ['error' => ['NOT_FOUND', 'Lokasi stok tidak ditemukan.', 404]];
            }
            if ($location->isStore()) {
                return ['error' => ['STORE_LOCATION_CANNOT_DELETE', 'Lokasi bawaan Store tidak bisa dihapus.', 422]];
            }

            $stockRows = ProductStockLocation::withoutGlobalScopes()
                ->where('stock_location_id', $location->id)
                ->lockForUpdate()
                ->get();
            if ($stockRows->contains(fn (ProductStockLocation $row): bool => (int) $row->quantity_pieces !== 0 || (int) $row->reserved_pieces !== 0)) {
                return ['error' => [
                    'STOCK_LOCATION_NOT_EMPTY',
                    "Gudang luar \"{$location->name}\" masih memiliki stok. Kosongkan stoknya dulu sebelum menghapus.",
                    422,
                ]];
            }

            $activeUsers = User::query()
                ->where('stock_location_id', $location->id)
                ->where('is_active', true)
                ->count();
            if ($activeUsers > 0) {
                return ['error' => [
                    'STOCK_LOCATION_HAS_ACTIVE_USERS',
                    "Gudang luar \"{$location->name}\" masih terikat {$activeUsers} akun admin gudang aktif. Nonaktifkan atau pindahkan akunnya dulu.",
                    422,
                ]];
            }

            $hasHistory = OrderItemStockAllocation::withoutGlobalScopes()
                ->where('stock_location_id', $location->id)
                ->exists()
                || WarehouseChecklist::withoutGlobalScopes()
                    ->where('stock_location_id', $location->id)
                    ->exists();
            if ($hasHistory) {
                return ['error' => [
                    'STOCK_LOCATION_HAS_HISTORY',
                    "Gudang luar \"{$location->name}\" sudah punya riwayat alokasi/checklist pesanan sehingga tidak bisa dihapus permanen. Nonaktifkan saja lokasinya.",
                    422,
                ]];
            }

            $snapshot = $location->toApiArray();

            // Baris stok qty 0 ikut dibersihkan; user nonaktif yang
            // terikat kehilangan ikatan lokasi (FK nullOnDelete).
            ProductStockLocation::withoutGlobalScopes()
                ->where('stock_location_id', $location->id)
                ->delete();
            $location->delete();

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'stock_location',
                'entity_id' => $snapshot['id'],
                'action' => 'stock_location.deleted',
                'changes' => ['before' => $snapshot],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return ['deleted' => true, 'stock_location' => $snapshot];
        });

        if (! empty($result['error'])) {
            [$code, $message, $status] = $result['error'];

            return ApiResponse::error($code, $message, $status);
        }

        return ApiResponse::success($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(StockLocation $location): array
    {
        $stock = ProductStockLocation::withoutGlobalScopes()
            ->where('stock_location_id', $location->id)
            ->selectRaw('COALESCE(SUM(quantity_pieces), 0) as total_quantity, COALESCE(SUM(reserved_pieces), 0) as total_reserved, COUNT(*) as product_count')
            ->first();

        return array_merge($location->toApiArray(), [
            'total_quantity_pieces' => (int) ($stock->total_quantity ?? 0),
            'total_reserved_pieces' => (int) ($stock->total_reserved ?? 0),
            'product_count' => (int) ($stock->product_count ?? 0),
            'active_user_count' => User::query()
                ->where('stock_location_id', $location->id)
                ->where('is_active', true)
                ->count(),
        ]);
    }
}

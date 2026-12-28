<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'item_code',
        'name',
        'sellable_stock',
        'selling_price_piece',
        'selling_price_box',
        'updated_at',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', 'string', Rule::in(self::SORTABLE_COLUMNS)],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 25);
        $sortBy = $validated['sort_by'] ?? 'name';
        $sortDir = $validated['sort_dir'] ?? 'asc';
        $search = trim((string) ($validated['search'] ?? ''));

        $query = Product::query()
            ->with('stockLocationRows')
            ->withSum('activeTemporaryHolds as temp_reserved_stock', 'held_pieces');

        if ($user->isSales() || $user->isWarehouse()) {
            $query->where('is_active', true);
        } elseif (array_key_exists('is_active', $validated)) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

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

        $query->orderBy($sortBy, $sortDir)->orderBy('id', 'asc');
        $paginator = $query->paginate($perPage);

        // Endpoint ini jalur admin/sales: akun multi-akses
        // sales+warehouse tetap menerima tampilan sales (dengan
        // harga); tampilan gudang tanpa harga hanya untuk akun
        // gudang murni lewat endpoint warehouse.
        $items = collect($paginator->items())->map(
            fn (Product $product): array => $user->isAdministrator()
                ? $product->toAdminInventoryArray()
                : ($user->isSales()
                    ? $product->toSalesInventoryArray()
                    : $product->toWarehouseInventoryArray())
        )->all();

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

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = Product::query()
            ->with('stockLocationRows')
            ->withSum('activeTemporaryHolds as temp_reserved_stock', 'held_pieces');
        if ($user->isSales() || $user->isWarehouse()) {
            $query->where('is_active', true);
        }

        $product = $query->findOrFail($id);

        return ApiResponse::success([
            'product' => $user->isAdministrator()
                ? $product->toAdminInventoryArray()
                : ($user->isSales()
                    ? $product->toSalesInventoryArray()
                    : $product->toWarehouseInventoryArray()),
        ]);
    }
}

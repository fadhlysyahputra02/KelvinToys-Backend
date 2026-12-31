<?php

namespace App\Http\Controllers\Api\V1\AdminGudang;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\QtyApprovalService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Koreksi qty item existing gudang luar oleh admin_gudang:
 * berapapun perubahannya wajib persetujuan admin utama dulu
 * (alasan singkat wajib), stok belum berubah selama menunggu.
 * Tidak boleh di bawah reservasi pesanan/hold/mutasi. Tanpa
 * harga/modal. Admin gudang tidak boleh menambah item, menghapus
 * baris stok, maupun mengoreksi qty menjadi 0; baris ber-qty
 * minimal disisakan 1 pcs, baris existing qty 0 boleh dinaikkan
 * lewat pengajuan.
 */
class AdminGudangProductController extends Controller
{
    public function __construct(
        private readonly QtyApprovalService $approvals,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'has_stock' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $perPage = (int) ($validated['per_page'] ?? 25);
        $search = trim((string) ($validated['search'] ?? ''));

        $query = Product::query()
            ->where('is_active', true)
            ->whereHas('stockLocationRows', function ($q) use ($location): void {
                $q->where('stock_location_id', $location->id);
            })
            ->with('stockLocationRows');

        if (! empty($validated['has_stock'])) {
            $query->whereHas('stockLocationRows', function ($q) use ($location): void {
                $q->where('stock_location_id', $location->id)
                    ->where('quantity_pieces', '>', 0);
            });
        }

        if ($search !== '') {
            $upperSearch = Product::normalizeItemCode($search);
            $escapedUpper = addcslashes($upperSearch, '%_\\');
            $escapedName = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escapedUpper, $escapedName): void {
                $q->where('item_code', 'like', "%{$escapedUpper}%")
                    ->orWhere('name', 'like', "%{$escapedName}%");
            });
        }

        $paginator = $query->orderBy('name')->orderBy('id')->paginate($perPage);

        return ApiResponse::success([
            'stock_location' => $location->toApiArray(),
            'items' => collect($paginator->items())
                ->map(fn (Product $product): array => $this->present($product, $location))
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
        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $product = Product::query()->where('is_active', true)->with('stockLocationRows')->find($id);
        if ($product === null) {
            return ApiResponse::error('NOT_FOUND', 'Barang tidak ditemukan.', 404);
        }

        return ApiResponse::success([
            'stock_location' => $location->toApiArray(),
            'product' => $this->present($product, $location),
        ]);
    }

    /**
     * Admin gudang tidak bisa menambah item sendiri. Item baru masuk
     * gudang hanya lewat Kirim ke Gudang Luar dari Store oleh Admin
     * Utama lalu checklist
     * penerimaan; endpoint lama ditutup agar tidak bisa bypass API.
     */
    public function store(Request $request): JsonResponse
    {
        return ApiResponse::error(
            'ADMIN_GUDANG_ADD_PRODUCT_FORBIDDEN',
            'Admin gudang tidak bisa menambah item sendiri. Item baru masuk gudang luar lewat Kirim ke Gudang Luar dari Store oleh Admin Utama.',
            410,
        );
    }

    /**
     * Ajukan koreksi qty: stok belum berubah sampai admin utama
     * menyetujui di menu Persetujuan Qty. Alasan wajib singkat.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $this->validateQtyPayload($request, requireProduct: false);

        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $result = $this->approvals->requestCorrection(
            actor: $actor,
            location: $location,
            productId: $id,
            quantityPieces: (int) $validated['quantity_pieces'],
            reason: (string) ($validated['reason'] ?? ''),
            ip: $request->ip(),
            ua: $request->userAgent(),
        );

        if (! empty($result['error'])) {
            [$code, $message, $status, $details] = $result['error'];

            return ApiResponse::error($code, $message, $status, $details);
        }

        $before = (int) $result['quantity_before'];
        $requested = (int) $result['quantity_requested'];
        $delta = $requested - $before;
        $signed = $delta > 0 ? "+{$delta}" : (string) $delta;

        return ApiResponse::success([
            'stock_location' => $location->toApiArray(),
            'product' => $this->present($result['product'], $location),
            'quantity_before' => $before,
            'quantity_after' => $before,
            'quantity_requested' => $requested,
            'delta_pieces' => $delta,
            'approval_required' => true,
            'qty_approval' => $result['approval']->toApiArray(),
            'message' => "Pengajuan koreksi qty {$before} -> {$requested} pcs (selisih {$signed}) terkirim. "
                .'Stok belum berubah; menunggu persetujuan Admin Utama.',
        ], 202);
    }

    /**
     * Admin gudang tidak dapat menghapus baris stok gudangnya.
     * Endpoint lama ditutup eksplisit agar tidak bisa bypass API;
     * qty hanya boleh dikoreksi naik/turun lewat PATCH (tidak ke 0).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        return ApiResponse::error(
            'ADMIN_GUDANG_DELETE_ROW_FORBIDDEN',
            'Admin gudang tidak bisa menghapus baris stok. Qty hanya bisa dikoreksi naik/turun dan tidak boleh menjadi 0.',
            410,
        );
    }
    private function validateQtyPayload(Request $request, bool $requireProduct): array
    {
        return $request->validate(['product_id'=>$requireProduct?['required','integer','min:1']:['prohibited'],'quantity_pieces'=>['required','integer','min:0','max:100000000'],'reason'=>['nullable','string','max:500'],'name'=>['prohibited'],'item_code'=>['prohibited'],'pieces_per_box'=>['prohibited'],'selling_price_piece'=>['prohibited'],'selling_price_box'=>['prohibited'],'latest_cost_piece'=>['prohibited'],'cost'=>['prohibited'],'is_active'=>['prohibited'],'stock_location_id'=>['prohibited']]);
    }
    private function present(Product $product, StockLocation $location): array { $data=$product->toWarehouseInventoryArray($location); $data['in_stock_location']=$product->relationLoaded('stockLocationRows')?$product->stockLocationRows->contains('stock_location_id',(int)$location->id):ProductStockLocation::withoutGlobalScopes()->where('product_id',$product->id)->where('stock_location_id',$location->id)->exists(); return $data; }
    private function actorLocation(User $actor): ?StockLocation { if(!$actor->isAdminGudang()||$actor->stock_location_id===null)return null; return StockLocation::withoutGlobalScopes()->where('store_id',$actor->store_id)->where('type',StockLocation::TYPE_EXTERNAL)->where('is_active',true)->find($actor->stock_location_id); }
    private function locationForbidden(): JsonResponse { return ApiResponse::error('ADMIN_GUDANG_LOCATION_REQUIRED','Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',403); }
}

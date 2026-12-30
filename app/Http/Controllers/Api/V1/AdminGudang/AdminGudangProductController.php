<?php

namespace App\Http\Controllers\Api\V1\AdminGudang;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Services\StockLocationService;
use App\Support\ApiResponse;
use App\Support\InventoryBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi qty gudang luar oleh admin_gudang terikat: naik/turun
 * langsung hanya mengubah gudang itu + total agregat, Store tidak
 * berubah, wajib notifikasi admin utama + log narasi. Tidak boleh
 * di bawah reservasi pesanan/hold/mutasi. Tanpa harga/modal.
 */
class AdminGudangProductController extends Controller
{
    public function __construct(
        private readonly StockLocationService $locations,
        private readonly AppNotificationService $notifications,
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
     * Tambahkan barang (yang sudah ada di katalog store) ke gudang luar
     * ini dengan qty awal, dipindahkan dari stok tersedia store.
     * Barang yang sudah ada di gudang ini ditolak; gunakan PATCH untuk
     * mengubah qty-nya.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateQtyPayload($request, requireProduct: true);

        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $result = $this->setQuantity(
            actor: $actor,
            location: $location,
            productId: (int) $validated['product_id'],
            quantityPieces: (int) $validated['quantity_pieces'],
            reason: $validated['reason'] ?? null,
            mustNotExist: true,
            request: $request,
        );

        return $this->respondSetQuantity($result, $location, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $this->validateQtyPayload($request, requireProduct: false);

        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $result = $this->setQuantity(
            actor: $actor,
            location: $location,
            productId: $id,
            quantityPieces: (int) $validated['quantity_pieces'],
            reason: $validated['reason'] ?? null,
            mustNotExist: false,
            request: $request,
        );

        return $this->respondSetQuantity($result, $location, 200);
    }

    /** Hapus baris = koreksi qty ke 0 (Store tidak berubah), lalu baris dihapus. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $actor = $request->user(); $location = $this->actorLocation($actor);
        if ($location === null) return $this->locationForbidden();
        $result = DB::transaction(function () use ($actor, $location, $id, $request): array {
            $product = Product::query()->lockForUpdate()->find($id);
            if ($product === null) return ['error' => ['NOT_FOUND', 'Barang tidak ditemukan.', 404, []]];
            $this->locations->ensureProductRows($product);
            $row = ProductStockLocation::withoutGlobalScopes()->where('product_id', $product->id)->where('stock_location_id', $location->id)->lockForUpdate()->first();
            if ($row === null) return ['error' => ['NOT_FOUND', 'Barang tidak ada di gudang luar ini.', 404, []]];
            $held = $this->locations->heldPiecesAtLocation((int) $product->id, (int) $location->id);
            if ((int) $row->reserved_pieces > 0 || $held > 0 || (int) ($row->transfer_reserved_pieces ?? 0) > 0) {
                return ['error' => ['STOCK_LOCATION_QTY_BELOW_BOOKED', 'Barang masih ter-reservasi/ter-hold/mutasi di gudang ini sehingga tidak bisa dihapus.', 422, ['reserved_pieces' => (int) $row->reserved_pieces, 'held_pieces' => $held, 'transfer_reserved_pieces' => (int) ($row->transfer_reserved_pieces ?? 0)]]];
            }
            $removed = (int) $row->quantity_pieces; $agg = (int) $product->sellable_stock;
            $storeLoc = $this->locations->ensureStoreLocation((int) $actor->store_id);
            $storeBefore = $this->storePhysicalPieces($product, $storeLoc);
            $product->sellable_stock = $agg - $removed;
            StockMovement::query()->create(['product_id'=>$product->id,'stock_location_id'=>$location->id,'from_stock_location_id'=>$location->id,'to_stock_location_id'=>null,'item_code_snapshot'=>$product->item_code,'product_name_snapshot'=>$product->name,'stock_bucket'=>StockMovement::BUCKET_SELLABLE,'movement_type'=>'external_warehouse_correction','quantity_delta'=>-$removed,'balance_before'=>$agg,'balance_after'=>$agg-$removed,'location_balance_before'=>$removed,'location_balance_after'=>0,'reserved_before'=>(int)$row->reserved_pieces,'reserved_after'=>(int)$row->reserved_pieces,'reference_type'=>'stock_location','reference_id'=>$location->id,'actor_id'=>$actor->id,'notes'=>"{$actor->name} mengoreksi stok {$product->name} ({$product->item_code}) di {$location->label()} dari {$removed} menjadi 0 pcs dan menghapus barisnya; stok Store tidak berubah."]);
            $row->delete(); $product->has_stock_history = true; $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1; $product->version = ((int) $product->version) + 1; $product->save();
            InventoryBroadcaster::dispatchAfterCommit($product->id, (int) $product->inventory_revision, 'external_warehouse_correction');
            AuditLog::query()->create(['store_id'=>$actor->store_id,'actor_id'=>$actor->id,'target_type'=>'product','entity_id'=>$product->id,'action'=>'external_warehouse_stock.removed','changes'=>['stock_location_id'=>(int)$location->id,'removed_quantity_pieces'=>$removed,'store_quantity_before'=>$storeBefore,'store_quantity_after'=>$storeBefore],'ip_address'=>$request->ip(),'user_agent'=>$request->userAgent()]);
            return ['product'=>$product,'removed'=>$removed,'store_before'=>$storeBefore];
        });
        if (!empty($result['error'])) { [$c,$m,$s,$d]=$result['error']; return ApiResponse::error($c,$m,$s,$d); }
        $this->notifyAdmins($actor,$location,$result['product'],'qty-nya dikoreksi menjadi 0 dan barisnya dihapus dari gudang luar; stok Store tidak berubah');
        return ApiResponse::success(['deleted'=>true,'product_id'=>(int)$result['product']->id,'removed_quantity_pieces'=>$result['removed'],'returned_to_store_quantity_pieces'=>0,'store_quantity_before'=>$result['store_before'],'store_quantity_after'=>$result['store_before'],'transfer_id'=>null,'stock_location'=>$location->toApiArray()]);
    }
    private function validateQtyPayload(Request $request, bool $requireProduct): array
    {
        return $request->validate(['product_id'=>$requireProduct?['required','integer','min:1']:['prohibited'],'quantity_pieces'=>['required','integer','min:0','max:100000000'],'reason'=>['nullable','string','min:3','max:500'],'name'=>['prohibited'],'item_code'=>['prohibited'],'pieces_per_box'=>['prohibited'],'selling_price_piece'=>['prohibited'],'selling_price_box'=>['prohibited'],'latest_cost_piece'=>['prohibited'],'cost'=>['prohibited'],'is_active'=>['prohibited'],'stock_location_id'=>['prohibited']]);
    }
    /** Koreksi qty absolut gudang ini saja; Store tidak berubah. */
    private function setQuantity(User $actor, StockLocation $location, int $productId, int $quantityPieces, ?string $reason, bool $mustNotExist, Request $request): array
    {
        return DB::transaction(function () use ($actor,$location,$productId,$quantityPieces,$reason,$mustNotExist,$request): array {
            $product = Product::query()->where('is_active', true)->lockForUpdate()->find($productId);
            if ($product === null) return ['error'=>['NOT_FOUND','Barang tidak ditemukan atau nonaktif.',404,[]]];
            $this->locations->ensureProductRows($product);
            $row = ProductStockLocation::withoutGlobalScopes()->where('product_id',$product->id)->where('stock_location_id',$location->id)->lockForUpdate()->first();
            if ($mustNotExist && $row !== null) return ['error'=>['PRODUCT_ALREADY_IN_STOCK_LOCATION',"Barang {$product->item_code} sudah ada di {$location->label()}. Gunakan ubah qty.",422,['quantity_pieces'=>(int)$row->quantity_pieces]]];
            $held = $this->locations->heldPiecesAtLocation((int)$product->id,(int)$location->id);
            $booked = ($row ? (int)$row->reserved_pieces + (int)($row->transfer_reserved_pieces ?? 0) : 0) + $held;
            if ($quantityPieces < $booked) return ['error'=>['STOCK_LOCATION_QTY_BELOW_BOOKED','Qty tidak boleh di bawah stok ter-reservasi/ter-hold/mutasi di gudang ini.',422,['reserved_pieces'=>$row?(int)$row->reserved_pieces:0,'held_pieces'=>$held,'transfer_reserved_pieces'=>$row?(int)($row->transfer_reserved_pieces??0):0]]];
            $before = $row ? (int)$row->quantity_pieces : 0; $delta = $quantityPieces - $before;
            $storeLoc = $this->locations->ensureStoreLocation((int)$actor->store_id); $storeBefore = $this->storePhysicalPieces($product,$storeLoc);
            $reasonText = $reason !== null && trim($reason) !== '' ? trim($reason) : "Koreksi qty {$location->label()} oleh {$actor->name}";
            if ($row === null) $row = ProductStockLocation::withoutGlobalScopes()->create(['store_id'=>(int)$actor->store_id,'product_id'=>(int)$product->id,'stock_location_id'=>(int)$location->id,'quantity_pieces'=>$quantityPieces,'reserved_pieces'=>0,'transfer_reserved_pieces'=>0]);
            else { $row->quantity_pieces=$quantityPieces; $row->save(); }
            if ($delta !== 0) {
                $agg=(int)$product->sellable_stock; $product->sellable_stock=$agg+$delta; $product->has_stock_history=true; $product->inventory_revision=((int)($product->inventory_revision??1))+1; $product->version=((int)$product->version)+1;
                StockMovement::query()->create(['product_id'=>$product->id,'stock_location_id'=>$location->id,'from_stock_location_id'=>$delta<0?(int)$location->id:null,'to_stock_location_id'=>$delta>0?(int)$location->id:null,'item_code_snapshot'=>$product->item_code,'product_name_snapshot'=>$product->name,'stock_bucket'=>StockMovement::BUCKET_SELLABLE,'movement_type'=>'external_warehouse_correction','quantity_delta'=>$delta,'balance_before'=>$agg,'balance_after'=>$agg+$delta,'location_balance_before'=>$before,'location_balance_after'=>$quantityPieces,'reserved_before'=>(int)$row->reserved_pieces,'reserved_after'=>(int)$row->reserved_pieces,'reference_type'=>'stock_location','reference_id'=>$location->id,'actor_id'=>$actor->id,'notes'=>"{$actor->name} mengoreksi stok {$product->name} ({$product->item_code}) di {$location->label()} dari {$before} menjadi {$quantityPieces} pcs; stok Store tidak berubah. Alasan: {$reasonText}"]);
                InventoryBroadcaster::dispatchAfterCommit($product->id,(int)$product->inventory_revision,'external_warehouse_correction');
            }
            $product->save();
            AuditLog::query()->create(['store_id'=>$actor->store_id,'actor_id'=>$actor->id,'target_type'=>'product','entity_id'=>$product->id,'action'=>$mustNotExist?'external_warehouse_stock.added':'external_warehouse_stock.updated','changes'=>['stock_location_id'=>(int)$location->id,'quantity_before'=>$before,'quantity_after'=>$quantityPieces,'delta_pieces'=>$delta,'store_quantity_before'=>$storeBefore,'store_quantity_after'=>$storeBefore,'reason'=>$reason],'ip_address'=>$request->ip(),'user_agent'=>$request->userAgent()]);
            $product->load('stockLocationRows');
            return ['product'=>$product,'quantity_before'=>$before,'quantity_after'=>$quantityPieces,'delta'=>$delta,'store_quantity_before'=>$storeBefore,'store_quantity_after'=>$storeBefore,'transfer_id'=>null];
        });
    }
    private function storePhysicalPieces(Product $product, StockLocation $storeLocation): int { $e=collect($this->locations->availabilityByLocation($product))->firstWhere('location.id',(int)$storeLocation->id); return (int)($e['quantity_pieces']??0); }
    private function respondSetQuantity(array $result, StockLocation $location, int $status): JsonResponse
    {
        if (!empty($result['error'])) { [$c,$m,$s,$d]=$result['error']; return ApiResponse::error($c,$m,$s,$d); }
        $actor=request()->user();
        if ((int)$result['delta']!==0) $this->notifyAdmins($actor,$location,$result['product'],"qty-nya dikoreksi dari {$result['quantity_before']} menjadi {$result['quantity_after']} pcs di gudang luar; stok Store tidak berubah");
        return ApiResponse::success(['stock_location'=>$location->toApiArray(),'product'=>$this->present($result['product'],$location),'quantity_before'=>$result['quantity_before'],'quantity_after'=>$result['quantity_after'],'store_quantity_before'=>$result['store_quantity_before'],'store_quantity_after'=>$result['store_quantity_after'],'transfer_id'=>null],$status);
    }
    private function notifyAdmins(User $actor, StockLocation $location, Product $product, string $verb): void
    {
        $this->notifications->notifyAdmins(storeId:(int)$actor->store_id,exceptUserId:(int)$actor->id,type:'external_warehouse_stock.changed',title:'Stok gudang luar berubah',body:"{$actor->name}: barang {$product->name} ({$product->item_code}) {$verb} {$location->name}.",targetType:'product',targetId:(int)$product->id,targetPath:"/admin/barang/{$product->id}",dedupeKey:'external_warehouse_stock:'.$location->id.':'.$product->id.':'.now()->timestamp.':'.uniqid());
    }
    private function present(Product $product, StockLocation $location): array { $data=$product->toWarehouseInventoryArray($location); $data['in_stock_location']=$product->relationLoaded('stockLocationRows')?$product->stockLocationRows->contains('stock_location_id',(int)$location->id):ProductStockLocation::withoutGlobalScopes()->where('product_id',$product->id)->where('stock_location_id',$location->id)->exists(); return $data; }
    private function actorLocation(User $actor): ?StockLocation { if(!$actor->isAdminGudang()||$actor->stock_location_id===null)return null; return StockLocation::withoutGlobalScopes()->where('store_id',$actor->store_id)->where('type',StockLocation::TYPE_EXTERNAL)->where('is_active',true)->find($actor->stock_location_id); }
    private function locationForbidden(): JsonResponse { return ApiResponse::error('ADMIN_GUDANG_LOCATION_REQUIRED','Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',403); }
}

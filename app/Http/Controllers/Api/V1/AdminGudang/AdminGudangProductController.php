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
use App\Services\StockTransferService;
use App\Support\ApiResponse;
use App\Support\InventoryBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stok gudang luar untuk role admin_gudang: hanya tambah/hapus/edit
 * qty stok di gudang luar tempat ia terikat. Tanpa harga jual/modal di
 * response, dan field master barang lain ditolak eksplisit.
 *
 * Semantik stok gudang luar = PINDAHAN dari store, bukan stok baru:
 * - tambah item qty N / edit qty naik: selisihnya diambil dari lokasi
 *   store (store 300 + tambah 5 -> store 295, gudang luar +5, total
 *   agregat tetap 300). Ditolak 422 INSUFFICIENT_AVAILABLE_STOCK bila
 *   selisih melebihi stok TERSEDIA store (fisik - reservasi pesanan
 *   confirmed - hold draft di store).
 * - edit qty turun / hapus baris ber-qty: DITOLAK 422
 *   WAREHOUSE_TRANSFER_APPROVAL_REQUIRED tanpa menggerakkan stok.
 *   Pindah gudang luar -> store oleh admin_gudang hanya lewat
 *   pengajuan POST /warehouse-transfer-requests (selisih qty untuk
 *   edit turun, qty penuh untuk hapus baris) yang baru mengurangi
 *   gudang luar setelah disetujui admin utama; endpoint lama ini
 *   tidak boleh menjadi jalan pintas tanpa persetujuan itu. Hapus
 *   langsung hanya baris kosong qty 0 (tidak ada stok berpindah).
 * Semua pindahan yang benar-benar terjadi atomik dalam satu
 * transaksi dan tercatat sebagai transfer
 * (stock_transfers + pasangan stock_movements transfer_out/
 * transfer_in ber-referensi stock_transfer, aktor, qty sebelum/
 * sesudah kedua lokasi) lewat StockTransferService yang sama dengan
 * transfer admin utama, jadi kedua jalur tidak dobel hitung. Total
 * agregat products.sellable_stock tidak pernah berubah di jalur ini;
 * stok baru hanya masuk lewat penerimaan admin utama (initial-stock/
 * restock berbiaya supplier) atau koreksi opname admin utama.
 *
 * Qty gudang luar tidak boleh diturunkan/dihapus di bawah bagian yang
 * sudah ter-reservasi pesanan confirmed + ter-hold draft di lokasi
 * itu.
 *
 * Setiap item response (daftar katalog/picker termasuk barang yang
 * belum ada di gudang luar, detail, dan response POST/PATCH)
 * memuat store_available_pieces: stok tersedia store (fisik −
 * reservasi confirmed − hold draft di store), batas selisih yang
 * boleh dipindahkan, agar dialog pindahan bisa menampilkan stok
 * store tersedia dan perkiraan sisa dari data asli. Tanpa harga/
 * modal dan tanpa rincian lokasi lain.
 */
class AdminGudangProductController extends Controller
{
    public function __construct(
        private readonly StockLocationService $locations,
        private readonly StockTransferService $transfers,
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

    /**
     * Hapus baris stok gudang luar ini. Hanya baris kosong qty 0 yang
     * bisa dihapus langsung (tidak ada stok yang berpindah). Baris
     * ber-qty ditolak 422 WAREHOUSE_TRANSFER_APPROVAL_REQUIRED tanpa
     * perubahan apa pun: qty-nya harus diajukan pindah ke store
     * lewat POST /warehouse-transfer-requests dan disetujui admin
     * utama dulu; sesudah disetujui barisnya kosong dan baru bisa
     * dihapus di sini. Ditolak juga bila masih ada reservasi/hold
     * aktif di lokasi ini.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $location = $this->actorLocation($actor);
        if ($location === null) {
            return $this->locationForbidden();
        }

        $result = DB::transaction(function () use ($actor, $location, $id, $request): array {
            $product = Product::query()->lockForUpdate()->find($id);
            if ($product === null) {
                return ['error' => ['NOT_FOUND', 'Barang tidak ditemukan.', 404, []]];
            }

            $this->locations->ensureProductRows($product);
            $row = ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('stock_location_id', $location->id)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                return ['error' => ['NOT_FOUND', 'Barang tidak ada di gudang luar ini.', 404, []]];
            }

            $held = $this->locations->heldPiecesAtLocation((int) $product->id, (int) $location->id);
            if ((int) $row->reserved_pieces > 0 || $held > 0) {
                return ['error' => [
                    'STOCK_LOCATION_QTY_BELOW_BOOKED',
                    'Barang masih ter-reservasi/ter-hold pesanan di gudang ini sehingga tidak bisa dihapus dari gudang.',
                    422,
                    ['reserved_pieces' => (int) $row->reserved_pieces, 'held_pieces' => $held],
                ]];
            }

            $removedQty = (int) $row->quantity_pieces;
            $storeLocation = $this->locations->ensureStoreLocation((int) $actor->store_id);
            $storeBefore = $this->storePhysicalPieces($product, $storeLocation);
            $transferId = null;

            if ($removedQty > 0) {
                // Baris ber-qty tidak boleh dihapus langsung: itu
                // memindahkan qty ke store tanpa persetujuan admin
                // utama. Tolak tanpa menggerakkan stok; pengajuannya
                // lewat POST /warehouse-transfer-requests sebesar
                // qty penuh baris ini.
                return ['error' => $this->approvalRequiredError(
                    product: $product,
                    location: $location,
                    storeLocation: $storeLocation,
                    quantityBefore: $removedQty,
                    quantityAfter: 0,
                    message: "Baris stok {$location->label()} masih berisi {$removedQty} pcs sehingga tidak bisa dihapus langsung. "
                        ."Ajukan pindah {$removedQty} pcs ke Store lewat menu Ajukan Pindah ke Store dan tunggu persetujuan Admin Utama; "
                        .'setelah disetujui qty berpindah ke Store dan baris kosongnya bisa dihapus. Stok belum berubah.',
                )];
            } else {
                // Hapus baris qty 0 tetap tercatat, tanpa transfer.
                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'stock_location_id' => $location->id,
                    'from_stock_location_id' => $location->id,
                    'to_stock_location_id' => $storeLocation->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                    'movement_type' => 'external_warehouse_stock_removed',
                    'quantity_delta' => 0,
                    'balance_before' => (int) $product->sellable_stock,
                    'balance_after' => (int) $product->sellable_stock,
                    'location_balance_before' => 0,
                    'location_balance_after' => 0,
                    'reserved_before' => (int) $row->reserved_pieces,
                    'reserved_after' => (int) $row->reserved_pieces,
                    'reference_type' => 'stock_location',
                    'reference_id' => $location->id,
                    'actor_id' => $actor->id,
                    'notes' => "Barang dihapus dari {$location->label()} oleh {$actor->name}",
                ]);
                $product->has_stock_history = true;
                $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'external_warehouse_stock_removed',
                );
            }

            $row->delete();

            $product->version = ((int) $product->version) + 1;
            $product->save();

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'product',
                'entity_id' => $product->id,
                'action' => 'external_warehouse_stock.removed',
                'changes' => [
                    'stock_location_id' => (int) $location->id,
                    'location_name' => $location->name,
                    'removed_quantity_pieces' => $removedQty,
                    'returned_to_store_quantity_pieces' => $removedQty,
                    'store_stock_location_id' => (int) $storeLocation->id,
                    'store_quantity_before' => $storeBefore,
                    'store_quantity_after' => $storeBefore + $removedQty,
                    'transfer_id' => $transferId,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return [
                'deleted' => true,
                'product_id' => (int) $product->id,
                'removed_quantity_pieces' => $removedQty,
                'store_quantity_before' => $storeBefore,
                'store_quantity_after' => $storeBefore + $removedQty,
                'transfer_id' => $transferId,
                'product' => $product,
            ];
        });

        if (! empty($result['error'])) {
            [$code, $message, $status, $details] = $result['error'];

            return ApiResponse::error($code, $message, $status, $details);
        }

        $this->notifyAdmins($actor, $location, $result['product'], 'baris kosongnya dihapus dari gudang luar');

        return ApiResponse::success([
            'deleted' => true,
            'product_id' => $result['product_id'],
            'removed_quantity_pieces' => $result['removed_quantity_pieces'],
            'returned_to_store_quantity_pieces' => $result['removed_quantity_pieces'],
            'store_quantity_before' => $result['store_quantity_before'],
            'store_quantity_after' => $result['store_quantity_after'],
            'transfer_id' => $result['transfer_id'],
            'stock_location' => $location->toApiArray(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateQtyPayload(Request $request, bool $requireProduct): array
    {
        return $request->validate([
            'product_id' => $requireProduct
                ? ['required', 'integer', 'min:1']
                : ['prohibited'],
            'quantity_pieces' => ['required', 'integer', 'min:0', 'max:100000000'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
            // Admin gudang hanya boleh mengubah qty gudangnya.
            'name' => ['prohibited'],
            'item_code' => ['prohibited'],
            'pieces_per_box' => ['prohibited'],
            'selling_price_piece' => ['prohibited'],
            'selling_price_box' => ['prohibited'],
            'latest_cost_piece' => ['prohibited'],
            'cost' => ['prohibited'],
            'is_active' => ['prohibited'],
            'stock_location_id' => ['prohibited'],
        ]);
    }

    /**
     * Set qty absolut gudang luar sebagai pindahan dari store:
     * selisih naik diambil dari stok tersedia store (ditolak bila
     * melebihi). Selisih turun DITOLAK 422
     * WAREHOUSE_TRANSFER_APPROVAL_REQUIRED tanpa menggerakkan stok:
     * pindah gudang luar -> store harus diajukan lewat
     * POST /warehouse-transfer-requests sebesar selisihnya dan
     * disetujui admin utama dulu. Atomik + tercatat transfer; total
     * agregat tidak berubah.
     *
     * @return array<string, mixed>
     */
    private function setQuantity(
        User $actor,
        StockLocation $location,
        int $productId,
        int $quantityPieces,
        ?string $reason,
        bool $mustNotExist,
        Request $request,
    ): array {
        return DB::transaction(function () use ($actor, $location, $productId, $quantityPieces, $reason, $mustNotExist, $request): array {
            $product = Product::query()->where('is_active', true)->lockForUpdate()->find($productId);
            if ($product === null) {
                return ['error' => ['NOT_FOUND', 'Barang tidak ditemukan atau nonaktif.', 404, []]];
            }

            $this->locations->ensureProductRows($product);
            $row = ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('stock_location_id', $location->id)
                ->lockForUpdate()
                ->first();

            if ($mustNotExist && $row !== null) {
                return ['error' => [
                    'PRODUCT_ALREADY_IN_STOCK_LOCATION',
                    "Barang {$product->item_code} sudah ada di {$location->label()}. Gunakan ubah qty untuk menyesuaikannya.",
                    422,
                    ['quantity_pieces' => (int) $row->quantity_pieces],
                ]];
            }

            $held = $this->locations->heldPiecesAtLocation((int) $product->id, (int) $location->id);
            $booked = ($row !== null ? (int) $row->reserved_pieces : 0) + $held;
            if ($quantityPieces < $booked) {
                return ['error' => [
                    'STOCK_LOCATION_QTY_BELOW_BOOKED',
                    'Qty tidak boleh di bawah stok yang sudah ter-reservasi/ter-hold pesanan di gudang ini.',
                    422,
                    ['reserved_pieces' => $row !== null ? (int) $row->reserved_pieces : 0, 'held_pieces' => $held],
                ]];
            }

            $beforeQty = $row !== null ? (int) $row->quantity_pieces : 0;
            $delta = $quantityPieces - $beforeQty;
            $storeLocation = $this->locations->ensureStoreLocation((int) $actor->store_id);
            $storeEntry = collect($this->locations->availabilityByLocation($product))
                ->firstWhere('location.id', (int) $storeLocation->id);
            $storeBefore = (int) ($storeEntry['quantity_pieces'] ?? 0);
            $storeAvailable = (int) ($storeEntry['available_pieces'] ?? 0);

            if ($delta < 0) {
                // Edit turun tidak boleh langsung mengurangi gudang
                // luar/menambah store: itu bypass persetujuan admin
                // utama. Tolak tanpa perubahan; selisihnya diajukan
                // lewat POST /warehouse-transfer-requests.
                $requested = -$delta;

                return ['error' => $this->approvalRequiredError(
                    product: $product,
                    location: $location,
                    storeLocation: $storeLocation,
                    quantityBefore: $beforeQty,
                    quantityAfter: $quantityPieces,
                    message: "Menurunkan qty {$location->label()} dari {$beforeQty} menjadi {$quantityPieces} pcs tidak bisa langsung. "
                        ."Selisih {$requested} pcs harus diajukan pindah ke Store lewat menu Ajukan Pindah ke Store "
                        .'dan disetujui Admin Utama dulu; sebelum disetujui stok gudang ini belum berkurang.',
                )];
            }

            if ($delta > $storeAvailable) {
                return ['error' => [
                    'INSUFFICIENT_AVAILABLE_STOCK',
                    'Qty gudang luar melebihi stok tersedia di lokasi store (fisik dikurangi reservasi dan hold). Stok gudang luar adalah pindahan dari store, bukan stok baru.',
                    422,
                    [
                        'product_id' => (int) $product->id,
                        'from_stock_location_id' => (int) $storeLocation->id,
                        'to_stock_location_id' => (int) $location->id,
                        'physical_pieces' => $storeBefore,
                        'reserved_pieces' => (int) ($storeEntry['reserved_pieces'] ?? 0),
                        'held_pieces' => (int) ($storeEntry['held_pieces'] ?? 0),
                        'available_pieces' => $storeAvailable,
                        'requested_pieces' => $delta,
                        'quantity_before' => $beforeQty,
                        'quantity_after' => $quantityPieces,
                    ],
                ]];
            }

            $transferId = null;
            $reasonText = $reason !== null && trim($reason) !== ''
                ? trim($reason)
                : "Qty {$location->label()} ditambah dari store oleh {$actor->name}";

            if ($delta > 0) {
                $transfer = $this->transfers->recordTransfer(
                    product: $product,
                    fromLocation: $storeLocation,
                    toLocation: $location,
                    quantityPieces: $delta,
                    reason: $reasonText,
                    actor: $actor,
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                    writeAudit: false,
                    broadcastReason: 'external_warehouse_adjustment',
                );
                $transferId = (int) $transfer->id;
            } else {
                // Tanpa perubahan qty tidak ada transfer; baris lokasi
                // tetap dibuat bila belum ada (tambah qty 0) dan
                // penyesuaian delta 0 tetap tercatat log.
                if ($row === null) {
                    $row = ProductStockLocation::withoutGlobalScopes()->create([
                        'store_id' => (int) $actor->store_id,
                        'product_id' => (int) $product->id,
                        'stock_location_id' => (int) $location->id,
                        'quantity_pieces' => $quantityPieces,
                        'reserved_pieces' => 0,
                    ]);
                }

                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'stock_location_id' => $location->id,
                    'from_stock_location_id' => $storeLocation->id,
                    'to_stock_location_id' => $location->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                    'movement_type' => 'external_warehouse_adjustment',
                    'quantity_delta' => 0,
                    'balance_before' => (int) $product->sellable_stock,
                    'balance_after' => (int) $product->sellable_stock,
                    'location_balance_before' => $beforeQty,
                    'location_balance_after' => $quantityPieces,
                    'reserved_before' => (int) $row->reserved_pieces,
                    'reserved_after' => (int) $row->reserved_pieces,
                    'reference_type' => 'stock_location',
                    'reference_id' => $location->id,
                    'actor_id' => $actor->id,
                    'notes' => $reasonText,
                ]);
            }

            if ($delta !== 0) {
                $product->version = ((int) $product->version) + 1;
                $product->save();
            }

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'product',
                'entity_id' => $product->id,
                'action' => $mustNotExist ? 'external_warehouse_stock.added' : 'external_warehouse_stock.updated',
                'changes' => [
                    'stock_location_id' => (int) $location->id,
                    'location_name' => $location->name,
                    'quantity_before' => $beforeQty,
                    'quantity_after' => $quantityPieces,
                    'delta_pieces' => $delta,
                    'store_stock_location_id' => (int) $storeLocation->id,
                    'store_quantity_before' => $storeBefore,
                    'store_quantity_after' => $storeBefore - $delta,
                    'transfer_id' => $transferId,
                    'reason' => $reason,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $product->load('stockLocationRows');

            return [
                'product' => $product,
                'quantity_before' => $beforeQty,
                'quantity_after' => $quantityPieces,
                'delta' => $delta,
                'store_quantity_before' => $storeBefore,
                'store_quantity_after' => $storeBefore - $delta,
                'transfer_id' => $transferId,
            ];
        });
    }

    /**
     * Penolakan edit turun/hapus ber-qty admin_gudang: stok tidak
     * bergerak, qty yang diminta pindah (selisih edit turun / qty
     * penuh hapus baris) harus diajukan dan disetujui admin utama.
     * Pesannya ditampilkan frontend apa adanya (dialog edit qty dan
     * hapus baris kosong menampilkan pesan penolakan backend).
     *
     * @return array{0: string, 1: string, 2: int, 3: array<string, mixed>}
     */
    private function approvalRequiredError(
        Product $product,
        StockLocation $location,
        StockLocation $storeLocation,
        int $quantityBefore,
        int $quantityAfter,
        string $message,
    ): array {
        return [
            'WAREHOUSE_TRANSFER_APPROVAL_REQUIRED',
            $message,
            422,
            [
                'product_id' => (int) $product->id,
                'direction' => 'warehouse_to_store',
                'from_stock_location_id' => (int) $location->id,
                'to_stock_location_id' => (int) $storeLocation->id,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'requested_pieces' => $quantityBefore - $quantityAfter,
                'requires_admin_approval' => true,
                'transfer_request_endpoint' => '/api/v1/warehouse-transfer-requests',
            ],
        ];
    }

    private function storePhysicalPieces(Product $product, StockLocation $storeLocation): int
    {
        $entry = collect($this->locations->availabilityByLocation($product))
            ->firstWhere('location.id', (int) $storeLocation->id);

        return (int) ($entry['quantity_pieces'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respondSetQuantity(array $result, StockLocation $location, int $status): JsonResponse
    {
        if (! empty($result['error'])) {
            [$code, $message, $errorStatus, $details] = $result['error'];

            return ApiResponse::error($code, $message, $errorStatus, $details);
        }

        /** @var User $actor */
        $actor = request()->user();
        if ((int) $result['delta'] !== 0) {
            $this->notifyAdmins($actor, $location, $result['product'], 'qty-nya disesuaikan di gudang luar');
        }

        return ApiResponse::success([
            'stock_location' => $location->toApiArray(),
            'product' => $this->present($result['product'], $location),
            'quantity_before' => $result['quantity_before'],
            'quantity_after' => $result['quantity_after'],
            'store_quantity_before' => $result['store_quantity_before'],
            'store_quantity_after' => $result['store_quantity_after'],
            'transfer_id' => $result['transfer_id'],
        ], $status);
    }

    private function notifyAdmins(User $actor, StockLocation $location, Product $product, string $verb): void
    {
        $this->notifications->notifyAdmins(
            storeId: (int) $actor->store_id,
            exceptUserId: (int) $actor->id,
            type: 'external_warehouse_stock.changed',
            title: 'Stok gudang luar berubah',
            body: "{$actor->name}: barang {$product->name} ({$product->item_code}) {$verb} {$location->name}.",
            targetType: 'product',
            targetId: (int) $product->id,
            targetPath: "/admin/barang/{$product->id}",
            dedupeKey: 'external_warehouse_stock:'.$location->id.':'.$product->id.':'.now()->timestamp,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Product $product, StockLocation $location): array
    {
        $data = $product->toWarehouseInventoryArray($location);
        $data['in_stock_location'] = $product->relationLoaded('stockLocationRows')
            ? $product->stockLocationRows->contains('stock_location_id', (int) $location->id)
            : ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('stock_location_id', $location->id)
                ->exists();

        return $data;
    }

    private function actorLocation(User $actor): ?StockLocation
    {
        if (! $actor->isAdminGudang() || $actor->stock_location_id === null) {
            return null;
        }

        $location = StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->where('type', StockLocation::TYPE_EXTERNAL)
            ->where('is_active', true)
            ->find($actor->stock_location_id);

        return $location;
    }

    private function locationForbidden(): JsonResponse
    {
        return ApiResponse::error(
            'ADMIN_GUDANG_LOCATION_REQUIRED',
            'Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',
            403,
        );
    }
}

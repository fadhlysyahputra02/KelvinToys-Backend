<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Support\BelowCostEvaluator;
use App\Support\InventoryBroadcaster;
use App\Support\ProductNameMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockReceiptService
{
    public function __construct(
        private readonly StockLocationService $stockLocations,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function post(
        string $type,
        string $idempotencyKey,
        array $items,
        ?string $notes,
        bool $acknowledgeZeroCost,
        bool $acknowledgeBelowCost,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $normalizedItems = array_map(static function (array $item): array {
            return [
                'product_id' => (int) $item['product_id'],
                'input_quantity' => (int) $item['input_quantity'],
                'input_unit' => (string) $item['input_unit'],
                'expected_pieces_per_box' => isset($item['expected_pieces_per_box']) ? (int) $item['expected_pieces_per_box'] : null,
                'unit_cost_piece' => ProductNameMatcher::formatDecimal($item['unit_cost_piece']),
                'set_as_latest_cost' => (bool) ($item['set_as_latest_cost'] ?? false),
                // Lokasi tujuan stok masuk; null = lokasi store.
                'stock_location_id' => isset($item['stock_location_id']) && $item['stock_location_id'] !== null
                    ? (int) $item['stock_location_id']
                    : null,
            ];
        }, $items);

        $payloadHash = hash('sha256', (string) json_encode([
            'type' => $type,
            'notes' => $notes !== null ? trim($notes) : null,
            'items' => $normalizedItems,
        ]));

        try {
            return DB::transaction(function () use (
                $type,
                $idempotencyKey,
                $payloadHash,
                $normalizedItems,
                $notes,
                $acknowledgeZeroCost,
                $acknowledgeBelowCost,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existing = StockReceipt::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->payload_hash !== $payloadHash) {
                        return [
                            'error' => [
                                'code' => 'IDEMPOTENCY_CONFLICT',
                                'message' => 'Idempotency key sudah digunakan dengan payload yang berbeda.',
                                'status' => 409,
                                'details' => [],
                            ],
                        ];
                    }

                    $existing->load(['creator', 'items.product']);

                    return [
                        'receipt' => $existing,
                        'idempotent_replay' => true,
                    ];
                }

                $productIds = array_values(array_unique(array_column($normalizedItems, 'product_id')));
                sort($productIds);

                $products = Product::query()
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($products->count() !== count($productIds)) {
                    return [
                        'error' => [
                            'code' => 'VALIDATION_ERROR',
                            'message' => 'Satu atau lebih produk tidak ditemukan.',
                            'status' => 422,
                            'details' => [],
                        ],
                    ];
                }

                foreach ($normalizedItems as $item) {
                    if ($item['stock_location_id'] !== null) {
                        $location = $this->stockLocations->resolveLocation(
                            (int) $actor->store_id,
                            $item['stock_location_id'],
                        );
                        if ($location === null || ! $location->is_active) {
                            return [
                                'error' => [
                                    'code' => 'STOCK_LOCATION_INVALID',
                                    'message' => 'Lokasi stok tujuan tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                                    'status' => 422,
                                    'details' => ['stock_location_id' => $item['stock_location_id']],
                                ],
                            ];
                        }
                    }
                }

                if ($type === StockReceipt::TYPE_INITIAL_STOCK) {
                    if (count($normalizedItems) !== count($productIds)) {
                        return [
                            'error' => [
                                'code' => 'INITIAL_STOCK_NOT_ALLOWED',
                                'message' => 'Produk yang sama tidak boleh muncul lebih dari satu kali pada stok awal.',
                                'status' => 422,
                                'details' => [],
                            ],
                        ];
                    }

                    $alreadyInitialized = $products
                        ->filter(static fn (Product $p): bool => (bool) $p->has_stock_history)
                        ->values()
                        ->map(static fn (Product $p): array => [
                            'id' => $p->id,
                            'item_code' => $p->item_code,
                            'name' => $p->name,
                        ])->all();

                    if ($alreadyInitialized !== []) {
                        return [
                            'error' => [
                                'code' => 'INITIAL_STOCK_NOT_ALLOWED',
                                'message' => 'Stok awal hanya dapat diinput satu kali untuk produk yang belum memiliki histori persediaan.',
                                'status' => 422,
                                'details' => ['products' => $alreadyInitialized],
                            ],
                        ];
                    }
                }

                $zeroCostProductIds = [];
                $belowCostWarnings = [];

                foreach ($normalizedItems as $item) {
                    /** @var Product $product */
                    $product = $products->get($item['product_id']);

                    if (
                        $item['input_unit'] === StockReceiptItem::UNIT_BOX
                        && $item['expected_pieces_per_box'] !== null
                        && (int) $product->pieces_per_box !== $item['expected_pieces_per_box']
                    ) {
                        return [
                            'error' => [
                                'code' => 'PIECES_PER_BOX_CONFLICT',
                                'message' => 'Konfigurasi isi dus produk telah berubah sejak preview. Periksa ulang sebelum menyimpan.',
                                'status' => 409,
                                'details' => [
                                    'product_id' => $product->id,
                                    'item_code' => $product->item_code,
                                    'expected_pieces_per_box' => $item['expected_pieces_per_box'],
                                    'current_pieces_per_box' => (int) $product->pieces_per_box,
                                ],
                            ],
                        ];
                    }

                    if (BelowCostEvaluator::isZero($item['unit_cost_piece'])) {
                        $zeroCostProductIds[] = $product->id;
                    }

                    $willApplyAsLatestCost = $product->latest_cost_piece === null || $item['set_as_latest_cost'];
                    if ($willApplyAsLatestCost) {
                        $warning = BelowCostEvaluator::evaluateProduct(
                            $product,
                            candidateCostPiece: $item['unit_cost_piece'],
                        );
                        if ($warning !== null) {
                            $belowCostWarnings[] = $warning;
                        }
                    }
                }

                if ($zeroCostProductIds !== [] && ! $acknowledgeZeroCost) {
                    return [
                        'error' => [
                            'code' => 'ZERO_COST_CONFIRMATION_REQUIRED',
                            'message' => 'Harga modal nol memerlukan konfirmasi eksplisit.',
                            'status' => 422,
                            'details' => [
                                'product_ids' => array_values(array_unique($zeroCostProductIds)),
                            ],
                        ],
                    ];
                }

                if ($belowCostWarnings !== [] && ! $acknowledgeBelowCost) {
                    return [
                        'error' => [
                            'code' => 'BELOW_COST_CONFIRMATION_REQUIRED',
                            'message' => 'Harga jual berada di bawah modal acuan terbaru. Konfirmasi untuk melanjutkan.',
                            'status' => 422,
                            'details' => [
                                'warnings' => $belowCostWarnings,
                            ],
                        ],
                    ];
                }

                $receipt = $this->createReceiptForLockedProducts(
                    type: $type,
                    idempotencyKey: $idempotencyKey,
                    payloadHash: $payloadHash,
                    normalizedItems: $normalizedItems,
                    products: $products,
                    notes: $notes,
                    actor: $actor,
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                );

                return [
                    'receipt' => $receipt,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (QueryException $e) {
            // Handle rare concurrent insert race on unique idempotency_key
            if ((string) $e->getCode() === '23000') {
                $existing = StockReceipt::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    if ($existing->payload_hash !== $payloadHash) {
                        return [
                            'error' => [
                                'code' => 'IDEMPOTENCY_CONFLICT',
                                'message' => 'Idempotency key sudah digunakan dengan payload yang berbeda.',
                                'status' => 409,
                                'details' => [],
                            ],
                        ];
                    }

                    $existing->load(['creator', 'items.product']);

                    return [
                        'receipt' => $existing,
                        'idempotent_replay' => true,
                    ];
                }
            }

            throw $e;
        }
    }

    /**
     * Create a stock receipt, its items, stock movements, cost histories, and audit log
     * inside an existing database transaction where target products are already locked.
     *
     * @param  array<int, array<string, mixed>>  $normalizedItems
     * @param  Collection<int, Product>  $products
     */
    public function createReceiptForLockedProducts(
        string $type,
        string $idempotencyKey,
        string $payloadHash,
        array $normalizedItems,
        Collection $products,
        ?string $notes,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        bool $broadcastPerProduct = true,
    ): StockReceipt {
        $now = now();
        $receipt = StockReceipt::query()->create([
            'receipt_number' => 'RCV-'.$now->format('YmdHis').'-'.strtoupper(Str::random(6)),
            'type' => $type,
            'idempotency_key' => $idempotencyKey,
            'payload_hash' => $payloadHash,
            'notes' => $notes !== null ? trim($notes) : null,
            'created_by' => $actor->id,
            'posted_at' => $now,
        ]);

        $auditSummary = [];

        foreach ($normalizedItems as $item) {
            /** @var Product $product */
            $product = $products->get($item['product_id']);
            $snapshotPiecesPerBox = (int) $product->pieces_per_box;
            $totalPieces = $item['input_unit'] === StockReceiptItem::UNIT_BOX
                ? $item['input_quantity'] * $snapshotPiecesPerBox
                : $item['input_quantity'];

            $lineTotalCost = BelowCostEvaluator::multiplyDecimal($item['unit_cost_piece'], $totalPieces);
            $costWasUnset = $product->latest_cost_piece === null;
            $effectiveSetAsLatestCost = $costWasUnset || $item['set_as_latest_cost'];

            $location = $this->stockLocations->resolveLocation(
                (int) $product->store_id,
                isset($item['stock_location_id']) && $item['stock_location_id'] !== null
                    ? (int) $item['stock_location_id']
                    : null,
            );

            StockReceiptItem::query()->create([
                'stock_receipt_id' => $receipt->id,
                'product_id' => $product->id,
                'stock_location_id' => $location?->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'input_quantity' => $item['input_quantity'],
                'input_unit' => $item['input_unit'],
                'snapshot_pieces_per_box' => $snapshotPiecesPerBox,
                'total_pieces' => $totalPieces,
                'unit_cost_piece' => $item['unit_cost_piece'],
                'line_total_cost' => $lineTotalCost,
                'set_as_latest_cost' => $effectiveSetAsLatestCost,
            ]);

            $balanceBefore = (int) $product->sellable_stock;
            $balanceAfter = $balanceBefore + $totalPieces;

            // Rincian lokasi ikut naik di lokasi tujuan (default store).
            $locationRows = $this->stockLocations->ensureProductRows($product);
            $locationRowBefore = $location !== null ? $locationRows->get((int) $location->id) : null;
            $locationBalanceBefore = $locationRowBefore !== null ? (int) $locationRowBefore->quantity_pieces : 0;
            $locationReservedBefore = $locationRowBefore !== null ? (int) $locationRowBefore->reserved_pieces : 0;
            if ($location !== null) {
                $this->stockLocations->addQuantityToLocation($product, (int) $location->id, $totalPieces);
            }

            $product->sellable_stock = $balanceAfter;
            $product->has_stock_history = true;
            $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;

            $costBefore = $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null;
            if ($effectiveSetAsLatestCost && $costBefore !== $item['unit_cost_piece']) {
                $product->latest_cost_piece = $item['unit_cost_piece'];

                ProductCostHistory::query()->create([
                    'product_id' => $product->id,
                    'item_code_snapshot' => $product->item_code,
                    'product_name_snapshot' => $product->name,
                    'cost_before' => $costBefore,
                    'cost_after' => $item['unit_cost_piece'],
                    'change_source' => $type,
                    'reference_type' => 'stock_receipt',
                    'reference_id' => $receipt->id,
                    'reason' => $costWasUnset
                        ? 'Penetapan modal acuan awal dari penerimaan '.$receipt->receipt_number
                        : 'Pembaruan modal acuan dari penerimaan '.$receipt->receipt_number,
                    'actor_id' => $actor->id,
                ]);
            }

            $product->save();

            // Import massal mematikan broadcast per barang agar tidak
            // mengirim ribuan event realtime dalam satu request; pemanggil
            // mengirim satu event ringkasan setelah import selesai.
            if ($broadcastPerProduct) {
                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'stock_receipt',
                    $actor->store_id !== null ? (int) $actor->store_id : null,
                );
            }

            StockMovement::query()->create([
                'product_id' => $product->id,
                'stock_location_id' => $location?->id,
                'from_stock_location_id' => null,
                'to_stock_location_id' => $location?->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'movement_type' => $type,
                'quantity_delta' => $totalPieces,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'location_balance_before' => $locationBalanceBefore,
                'location_balance_after' => $locationBalanceBefore + $totalPieces,
                'reserved_before' => $locationReservedBefore,
                'reserved_after' => $locationReservedBefore,
                'reference_type' => 'stock_receipt',
                'reference_id' => $receipt->id,
                'actor_id' => $actor->id,
                'notes' => $receipt->notes,
            ]);

            $auditSummary[] = [
                'product_id' => $product->id,
                'stock_location_id' => $location?->id,
                'total_pieces' => $totalPieces,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
            ];
        }

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'target_type' => 'stock_receipt',
            'entity_id' => $receipt->id,
            'action' => $type === StockReceipt::TYPE_INITIAL_STOCK
                ? 'inventory.initial_stock_posted'
                : 'inventory.restock_posted',
            'changes' => [
                'receipt_number' => $receipt->receipt_number,
                'items' => $auditSummary,
            ],
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);

        $receipt->load(['creator', 'items.product']);

        return $receipt;
    }
}

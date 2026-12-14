<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\BelowCostEvaluator;
use App\Support\ProductNameMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class UnifiedProductService
{
    public function __construct(
        private readonly StockReceiptService $receiptService,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(
        string $idempotencyKey,
        array $data,
        bool $acknowledgeSimilarName,
        bool $acknowledgeZeroCost,
        bool $acknowledgeBelowCost,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $itemCode = Product::normalizeItemCode((string) $data['item_code']);
        $name = trim((string) $data['name']);
        $piecesPerBox = (int) $data['pieces_per_box'];
        $sellingPricePiece = ProductNameMatcher::formatDecimal($data['selling_price_piece']);
        $sellingPriceBox = ProductNameMatcher::formatDecimal($data['selling_price_box']);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
        $latestCostPiece = isset($data['latest_cost_piece']) && $data['latest_cost_piece'] !== null
            ? ProductNameMatcher::formatDecimal($data['latest_cost_piece'])
            : null;

        $initialStock = null;
        if (isset($data['initial_stock']) && is_array($data['initial_stock'])) {
            $initialStock = [
                'input_quantity' => (int) $data['initial_stock']['input_quantity'],
                'input_unit' => (string) $data['initial_stock']['input_unit'],
                'notes' => isset($data['initial_stock']['notes']) && $data['initial_stock']['notes'] !== null
                    ? trim((string) $data['initial_stock']['notes'])
                    : null,
            ];
        }

        $payloadHash = hash('sha256', (string) json_encode([
            'item_code' => $itemCode,
            'name' => $name,
            'pieces_per_box' => $piecesPerBox,
            'selling_price_piece' => $sellingPricePiece,
            'selling_price_box' => $sellingPriceBox,
            'is_active' => $isActive,
            'latest_cost_piece' => $latestCostPiece,
            'initial_stock' => $initialStock,
        ]));

        try {
            return DB::transaction(function () use (
                $idempotencyKey,
                $payloadHash,
                $itemCode,
                $name,
                $piecesPerBox,
                $sellingPricePiece,
                $sellingPriceBox,
                $isActive,
                $latestCostPiece,
                $initialStock,
                $acknowledgeSimilarName,
                $acknowledgeZeroCost,
                $acknowledgeBelowCost,
                $actor,
                $ipAddress,
                $userAgent,
            ): array {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_UNIFIED_PRODUCT_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingKey($existingKey, $payloadHash);
                }

                // Check item_code uniqueness AFTER idempotency replay check (including soft-deleted products)
                $codeExists = Product::withTrashed()
                    ->where('item_code', $itemCode)
                    ->lockForUpdate()
                    ->exists();

                if ($codeExists) {
                    return [
                        'error' => [
                            'code' => 'VALIDATION_ERROR',
                            'message' => 'Data yang dikirim tidak valid.',
                            'status' => 422,
                            'details' => [
                                'item_code' => ['Kode item sudah digunakan.'],
                            ],
                        ],
                    ];
                }

                // Deterministic warning evaluation BEFORE any permanent write:
                // 1. Similar name -> 2. Zero cost -> 3. Below cost
                $candidates = ProductNameMatcher::findCandidates($name);
                if ($candidates !== [] && ! $acknowledgeSimilarName) {
                    return [
                        'error' => [
                            'code' => 'SIMILAR_NAME_CONFIRMATION_REQUIRED',
                            'message' => 'Ditemukan barang dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.',
                            'status' => 422,
                            'details' => ['candidates' => $candidates],
                        ],
                    ];
                }

                if ($latestCostPiece !== null && BelowCostEvaluator::isZero($latestCostPiece) && ! $acknowledgeZeroCost) {
                    return [
                        'error' => [
                            'code' => 'ZERO_COST_CONFIRMATION_REQUIRED',
                            'message' => 'Harga modal nol memerlukan konfirmasi eksplisit.',
                            'status' => 422,
                            'details' => ['item_code' => $itemCode],
                        ],
                    ];
                }

                if ($latestCostPiece !== null) {
                    $previewProduct = new Product();
                    $previewProduct->forceFill([
                        'id' => 0,
                        'item_code' => $itemCode,
                        'name' => $name,
                        'pieces_per_box' => $piecesPerBox,
                        'selling_price_piece' => $sellingPricePiece,
                        'selling_price_box' => $sellingPriceBox,
                    ]);

                    $warning = BelowCostEvaluator::evaluateProduct($previewProduct, candidateCostPiece: $latestCostPiece);
                    if ($warning !== null && ! $acknowledgeBelowCost) {
                        return [
                            'error' => [
                                'code' => 'BELOW_COST_CONFIRMATION_REQUIRED',
                                'message' => 'Harga jual berada di bawah modal acuan terbaru. Konfirmasi untuk melanjutkan.',
                                'status' => 422,
                                'details' => ['warnings' => [$warning]],
                            ],
                        ];
                    }
                }

                $product = new Product();
                $product->forceFill([
                    'item_code' => $itemCode,
                    'name' => $name,
                    'normalized_name' => Product::normalizeName($name),
                    'pieces_per_box' => $piecesPerBox,
                    'selling_price_piece' => $sellingPricePiece,
                    'selling_price_box' => $sellingPriceBox,
                    'sellable_stock' => 0,
                    'latest_cost_piece' => null,
                    'has_stock_history' => false,
                    'is_active' => $isActive,
                    'version' => 1,
                ]);
                $product->save();

                $receipt = null;

                if ($initialStock !== null) {
                    // Case C: Create product + initial stock + cost atomically
                    $normalizedItems = [[
                        'product_id' => $product->id,
                        'input_quantity' => $initialStock['input_quantity'],
                        'input_unit' => $initialStock['input_unit'],
                        'expected_pieces_per_box' => $piecesPerBox,
                        'unit_cost_piece' => $latestCostPiece,
                        'set_as_latest_cost' => true,
                    ]];

                    $receipt = $this->receiptService->createReceiptForLockedProducts(
                        type: StockReceipt::TYPE_INITIAL_STOCK,
                        idempotencyKey: 'unified:'.$actor->id.':'.$idempotencyKey,
                        payloadHash: $payloadHash,
                        normalizedItems: $normalizedItems,
                        products: collect([$product->id => $product]),
                        notes: $initialStock['notes'],
                        actor: $actor,
                        ipAddress: $ipAddress,
                        userAgent: $userAgent,
                    );
                } elseif ($latestCostPiece !== null) {
                    // Case B: Cost set without initial stock -> has_stock_history stays false!
                    $product->latest_cost_piece = $latestCostPiece;
                    $product->save();

                    ProductCostHistory::query()->create([
                        'product_id' => $product->id,
                        'cost_before' => null,
                        'cost_after' => $latestCostPiece,
                        'change_source' => ProductCostHistory::SOURCE_MANUAL_ADJUSTMENT,
                        'reference_type' => null,
                        'reference_id' => null,
                        'reason' => 'Penetapan modal acuan awal saat pembuatan barang',
                        'actor_id' => $actor->id,
                    ]);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'product',
                    'entity_id' => $product->id,
                    'action' => 'product.created',
                    'changes' => [
                        'after' => [
                            'item_code' => $product->item_code,
                            'name' => $product->name,
                            'pieces_per_box' => (int) $product->pieces_per_box,
                            'selling_price_piece' => (string) $product->selling_price_piece,
                            'selling_price_box' => (string) $product->selling_price_box,
                            'latest_cost_piece' => $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null,
                            'sellable_stock' => (int) $product->sellable_stock,
                            'is_active' => (bool) $product->is_active,
                            'version' => (int) $product->version,
                        ],
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);

                IdempotencyKey::query()->create([
                    'actor_id' => $actor->id,
                    'operation' => IdempotencyKey::OP_UNIFIED_PRODUCT_CREATE,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'resource_type' => 'product',
                    'resource_id' => $product->id,
                    'receipt_id' => $receipt?->id,
                ]);

                return [
                    'product' => $product->refresh(),
                    'receipt' => $receipt,
                    'idempotent_replay' => false,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $existingKey = IdempotencyKey::query()
                    ->where('actor_id', $actor->id)
                    ->where('operation', IdempotencyKey::OP_UNIFIED_PRODUCT_CREATE)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingKey !== null) {
                    return $this->resolveExistingKey($existingKey, $payloadHash);
                }

                return [
                    'error' => [
                        'code' => 'VALIDATION_ERROR',
                        'message' => 'Data yang dikirim tidak valid.',
                        'status' => 422,
                        'details' => [
                            'item_code' => ['Kode item sudah digunakan.'],
                        ],
                    ],
                ];
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveExistingKey(IdempotencyKey $existingKey, string $payloadHash): array
    {
        if ($existingKey->payload_hash !== $payloadHash) {
            return [
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => 'Idempotency key sudah digunakan dengan payload yang berbeda.',
                    'status' => 409,
                    'details' => [],
                ],
            ];
        }

        $product = Product::query()->find($existingKey->resource_id);
        if ($product === null) {
            return [
                'error' => [
                    'code' => 'IDEMPOTENCY_RESOURCE_DELETED',
                    'message' => 'Barang dari hasil operasi sebelumnya telah dihapus. Gunakan idempotency_key baru untuk membuat barang baru.',
                    'status' => 410,
                    'details' => [
                        'deleted_product_id' => (int) $existingKey->resource_id,
                    ],
                ],
            ];
        }

        $receipt = $existingKey->receipt_id !== null
            ? StockReceipt::query()->with(['creator', 'items.product'])->find($existingKey->receipt_id)
            : null;

        return [
            'product' => $product,
            'receipt' => $receipt,
            'idempotent_replay' => true,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\SaleItem;
use App\Models\SalesReturnInspectionItem;
use App\Models\SalesReturnItem;
use App\Models\StockHold;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\StockReceiptItem;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProductDeleteService
{
    /**
     * Evaluate whether a product is eligible for permanent deletion.
     *
     * @return array{eligible: bool, reasons: list<string>}
     */
    public function checkEligibility(Product $product): array
    {
        $reasons = [];

        if ((int) $product->sellable_stock !== 0) {
            $reasons[] = 'sellable_stock_non_zero';
        }

        if ((int) $product->reserved_stock !== 0) {
            $reasons[] = 'reserved_stock_non_zero';
        }

        if ((int) $product->unsellable_stock !== 0) {
            $reasons[] = 'unsellable_stock_non_zero';
        }

        if ((int) ($product->return_pending_inspection_stock ?? 0) !== 0) {
            $reasons[] = 'return_pending_inspection_stock_non_zero';
        }

        if ((bool) $product->has_stock_history) {
            $reasons[] = 'has_stock_history';
        }

        if (StockReceiptItem::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_stock_receipt_items';
        }

        if (StockMovement::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_stock_movements';
        }

        if (StockOperation::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_stock_operations';
        }

        if (OrderItem::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_order_items';
        }

        if (StockReservation::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_stock_reservations';
        }

        if (StockHold::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_stock_holds';
        }

        if (SaleItem::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_sale_items';
        }

        if (SalesReturnItem::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_sales_return_items';
        }

        if (SalesReturnInspectionItem::query()->where('product_id', $product->id)->exists()) {
            $reasons[] = 'has_sales_return_inspection_items';
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
        ];
    }

    /**
     * Atomically hard-delete an active/inactive (non-trashed) product if eligible.
     *
     * @return array<string, mixed>
     */
    public function hardDelete(
        int $productId,
        int $expectedVersion,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($productId, $expectedVersion, $actor, $ipAddress, $userAgent): array {
            $product = Product::query()->lockForUpdate()->find($productId);

            if ($product === null) {
                return ['not_found' => true];
            }

            if ((int) $product->version !== $expectedVersion) {
                return [
                    'conflict' => true,
                    'product' => $product,
                ];
            }

            return $this->executeHardDeleteLocked(
                product: $product,
                actorId: $actor->id,
                action: 'product.deleted',
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );
        });
    }

    /**
     * Atomically hard-delete an existing soft-deleted product if eligible.
     *
     * @return array<string, mixed>
     */
    public function purgeSoftDeleted(int $productId): array
    {
        return DB::transaction(function () use ($productId): array {
            $product = Product::onlyTrashed()->lockForUpdate()->find($productId);

            if ($product === null) {
                return ['not_found' => true];
            }

            return $this->executeHardDeleteLocked(
                product: $product,
                actorId: null,
                action: 'product.purged_soft_deleted',
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function executeHardDeleteLocked(
        Product $product,
        ?int $actorId,
        string $action,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $eligibility = $this->checkEligibility($product);

        if (! $eligibility['eligible']) {
            return [
                'blocked' => true,
                'reasons' => $eligibility['reasons'],
            ];
        }

        $deletedId = (int) $product->id;
        $itemCode = (string) $product->item_code;
        $before = [
            'id' => $deletedId,
            'item_code' => $itemCode,
            'name' => $product->name,
            'is_active' => (bool) $product->is_active,
            'latest_cost_piece' => $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null,
        ];

        $cleanedCostHistories = ProductCostHistory::query()
            ->where('product_id', $deletedId)
            ->delete();

        $product->forceDelete();

        AuditLog::query()->create([
            'actor_id' => $actorId,
            'target_type' => 'product',
            'entity_id' => $deletedId,
            'action' => $action,
            'changes' => [
                'before' => $before,
                'hard_deleted' => true,
                'cleaned_cost_history_count' => $cleanedCostHistories,
            ],
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);

        return [
            'deleted' => true,
            'product_id' => $deletedId,
            'item_code' => $itemCode,
            'cleaned_cost_history_count' => $cleanedCostHistories,
        ];
    }
}

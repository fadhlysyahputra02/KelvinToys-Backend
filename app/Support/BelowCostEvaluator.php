<?php

namespace App\Support;

use App\Models\Product;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class BelowCostEvaluator
{
    public static function multiplyDecimal(string $unitCost, int $quantity): string
    {
        return BigDecimal::of($unitCost)
            ->multipliedBy($quantity)
            ->toScale(2, RoundingMode::HalfUp)
            ->__toString();
    }

    public static function isZero(string $decimal): bool
    {
        return BigDecimal::of($decimal)->isZero();
    }

    /**
     * Evaluate whether piece or box selling price is below latest cost.
     * Returns null when cost is unset (null) or both prices are >= cost.
     *
     * @return array<string, mixed>|null
     */
    public static function evaluateProduct(
        Product $product,
        ?string $candidateCostPiece = null,
        ?string $candidateSellingPiece = null,
        ?string $candidateSellingBox = null,
        ?int $candidatePiecesPerBox = null,
    ): ?array {
        $costRaw = $candidateCostPiece ?? ($product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null);
        if ($costRaw === null) {
            return null;
        }

        $costPiece = BigDecimal::of($costRaw)->toScale(2, RoundingMode::HalfUp);
        $piecesPerBox = $candidatePiecesPerBox ?? (int) $product->pieces_per_box;
        $expectedBoxCost = $costPiece->multipliedBy($piecesPerBox)->toScale(2, RoundingMode::HalfUp);

        $sellingPiece = BigDecimal::of($candidateSellingPiece ?? (string) $product->selling_price_piece)
            ->toScale(2, RoundingMode::HalfUp);
        $sellingBox = BigDecimal::of($candidateSellingBox ?? (string) $product->selling_price_box)
            ->toScale(2, RoundingMode::HalfUp);

        $pieceBelowCost = $sellingPiece->isLessThan($costPiece);
        $boxBelowCost = $sellingBox->isLessThan($expectedBoxCost);

        if (! $pieceBelowCost && ! $boxBelowCost) {
            return null;
        }

        return [
            'product_id' => $product->id,
            'item_code' => $product->item_code,
            'name' => $product->name,
            'latest_cost_piece' => $costPiece->__toString(),
            'pieces_per_box' => $piecesPerBox,
            'expected_box_cost' => $expectedBoxCost->__toString(),
            'selling_price_piece' => $sellingPiece->__toString(),
            'selling_price_box' => $sellingBox->__toString(),
            'piece_below_cost' => $pieceBelowCost,
            'box_below_cost' => $boxBelowCost,
        ];
    }
}

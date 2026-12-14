<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductBookingController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = Product::query()
            ->withSum('activeTemporaryHolds as temp_reserved_stock', 'held_pieces');

        if ($user->isSales()) {
            $query->where('is_active', true);
        }

        $product = $query->findOrFail($id);

        $confirmedBookings = StockReservation::query()
            ->join('users', 'users.id', '=', 'stock_reservations.owner_id')
            ->where('stock_reservations.product_id', $product->id)
            ->where('stock_reservations.status', StockReservation::STATUS_ACTIVE)
            ->groupBy('stock_reservations.owner_id', 'users.name')
            ->orderByDesc('reserved_pieces')
            ->orderBy('users.name')
            ->selectRaw('users.name as sales_name, SUM(stock_reservations.reserved_pieces) as reserved_pieces')
            ->get()
            ->map(static fn ($row): array => [
                'sales_name' => (string) $row->sales_name,
                'reserved_pieces' => (int) $row->reserved_pieces,
                'hold_type' => 'confirmed',
                'expires_at' => null,
            ])
            ->all();

        $temporaryHolds = StockHold::query()
            ->join('users', 'users.id', '=', 'stock_holds.owner_id')
            ->where('stock_holds.product_id', $product->id)
            ->where('stock_holds.status', StockHold::STATUS_ACTIVE)
            ->where('stock_holds.expires_at', '>', now())
            ->groupBy('stock_holds.owner_id', 'users.name')
            ->orderByDesc('held_pieces')
            ->orderBy('users.name')
            ->selectRaw('users.name as sales_name, SUM(stock_holds.held_pieces) as held_pieces, MAX(stock_holds.expires_at) as max_expires_at')
            ->get()
            ->map(static fn ($row): array => [
                'sales_name' => (string) $row->sales_name,
                'reserved_pieces' => (int) $row->held_pieces,
                'hold_type' => 'temporary',
                'expires_at' => $row->max_expires_at ? \Illuminate\Support\Carbon::parse((string) $row->max_expires_at)->toIso8601String() : null,
            ])
            ->all();

        $tempHeld = $product->activeTemporaryHeldStock();

        return ApiResponse::success([
            'product' => [
                'id' => $product->id,
                'item_code' => $product->item_code,
                'name' => $product->name,
                'sellable_stock' => (int) $product->sellable_stock,
                'reserved_stock' => (int) $product->reserved_stock,
                'temp_reserved_stock' => $tempHeld,
                'available_stock' => $product->availableStock($tempHeld),
                'inventory_revision' => (int) ($product->inventory_revision ?? 1),
            ],
            'bookings' => array_merge($confirmedBookings, $temporaryHolds),
            'server_time' => now()->toIso8601String(),
        ]);
    }
}

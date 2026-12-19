<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public const EVENT_PRINT_REQUESTED = 'print_requested';

    public const EVENT_DOWNLOAD_REQUESTED = 'download_requested';

    public function showBySale(Request $request, int $id): JsonResponse
    {
        $sale = Sale::query()
            ->with(['salesOwner', 'items' => fn ($query) => $query->orderBy('id')])
            ->find($id);

        if ($sale === null) {
            return ApiResponse::error(
                'SALE_NOT_FOUND',
                'Penjualan final tidak ditemukan.',
                404
            );
        }

        $this->recordAudit($request, $sale, 'invoice.accessed', [
            'order_id' => $sale->order_id,
            'sale_number' => $sale->sale_number,
            'lookup' => 'sale_id',
        ]);

        return ApiResponse::success($this->buildInvoicePayload($sale));
    }

    public function showByOrder(Request $request, int $id): JsonResponse
    {
        $order = Order::query()->find($id);

        if ($order === null) {
            return ApiResponse::error(
                'ORDER_NOT_FOUND',
                'Pesanan tidak ditemukan.',
                404
            );
        }

        if ($order->status !== Order::STATUS_FINALIZED) {
            return ApiResponse::error(
                'ORDER_NOT_FINALIZED',
                'Invoice hanya tersedia untuk penjualan yang sudah difinalisasi.',
                422,
                ['order_status' => $order->status]
            );
        }

        $sale = Sale::query()
            ->with(['salesOwner', 'items' => fn ($query) => $query->orderBy('id')])
            ->where('order_id', $order->id)
            ->first();

        if ($sale === null) {
            return ApiResponse::error(
                'SALE_NOT_FOUND',
                'Data penjualan final tidak ditemukan.',
                404
            );
        }

        $this->recordAudit($request, $sale, 'invoice.accessed', [
            'order_id' => $sale->order_id,
            'sale_number' => $sale->sale_number,
            'lookup' => 'order_id',
        ]);

        return ApiResponse::success($this->buildInvoicePayload($sale));
    }

    public function recordEvent(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in([
                self::EVENT_PRINT_REQUESTED,
                self::EVENT_DOWNLOAD_REQUESTED,
            ])],
            'channel' => ['nullable', 'string', Rule::in(['pdf', 'browser', 'thermal'])],
        ]);

        $sale = Sale::query()->find($id);

        if ($sale === null) {
            return ApiResponse::error(
                'SALE_NOT_FOUND',
                'Penjualan final tidak ditemukan.',
                404
            );
        }

        $recorded = $this->recordAudit($request, $sale, 'invoice.'.$validated['action'], [
            'order_id' => $sale->order_id,
            'sale_number' => $sale->sale_number,
            'event' => $validated['action'],
            'channel' => $validated['channel'] ?? null,
            'physical_print_confirmed' => false,
        ]);

        return ApiResponse::success([
            'sale_id' => $sale->id,
            'action' => $validated['action'],
            'channel' => $validated['channel'] ?? null,
            'audit_recorded' => $recorded,
            'recorded_at' => now()->setTimezone((string) config('invoice.display_timezone', 'Asia/Jakarta'))->toIso8601String(),
        ], 201);
    }

    /**
     * Build the filtered, snapshot-only invoice payload without cost/HPP/profit or SI number.
     *
     * @return array<string, mixed>
     */
    private function buildInvoicePayload(Sale $sale): array
    {
        $displayTimezone = (string) config('invoice.display_timezone', 'Asia/Jakarta');

        $items = $sale->items
            ->values()
            ->map(function (SaleItem $item, int $index): array {
                return [
                    'line_number' => $index + 1,
                    'item_code' => $item->item_code_snapshot,
                    'name' => $item->product_name_snapshot,
                    'quantity' => (int) $item->input_quantity,
                    'unit' => $item->input_unit,
                    'pieces_per_box' => (int) $item->snapshot_pieces_per_box,
                    'total_pieces' => (int) $item->total_pieces,
                    'unit_price' => (string) $item->unit_price_snapshot,
                    'gross_line_amount' => (string) $item->gross_line_amount,
                    'discount_amount' => (string) $item->discount_amount,
                    'net_line_amount' => (string) $item->net_line_amount,
                ];
            })
            ->all();

        $salesNameSnapshot = $sale->sales_owner_name_snapshot;
        $salesName = $salesNameSnapshot ?? $sale->salesOwner?->name;

        return [
            'store' => [
                'name' => (string) ($sale->store?->name ?? config('invoice.store.name', 'Kelvin Toys')),
                'address' => config('invoice.store.address'),
                'phone' => config('invoice.store.phone'),
            ],
            'transaction_id' => $sale->id,
            'transaction_reference' => $sale->sale_number,
            'order_id' => $sale->order_id,
            'transaction_at' => $sale->finalized_at?->copy()->setTimezone($displayTimezone)->toIso8601String(),
            'transaction_at_utc' => $sale->finalized_at?->copy()->utc()->toIso8601String(),
            'display_timezone' => $displayTimezone,
            'customer_name' => $sale->customer_name_snapshot,
            'customer_type' => $sale->customer_type,
            'sales_name' => $salesName,
            'sales_name_is_snapshot' => $salesNameSnapshot !== null,
            'items' => $items,
            'item_count' => count($items),
            'totals' => [
                'subtotal_before_discount' => (string) $sale->gross_total,
                'discount_total' => (string) $sale->discount_total,
                'net_total' => (string) $sale->net_total,
                'payment_method' => $sale->payment_method,
                'cash_applied' => (string) $sale->cash_applied,
                'transfer_amount' => (string) $sale->transfer_amount,
                'cash_tendered' => (string) $sale->cash_tendered,
                'change_amount' => (string) $sale->change_amount,
                'transfer_reference' => $sale->transfer_reference,
                'paid_at' => $sale->paid_at?->copy()->setTimezone($displayTimezone)->toIso8601String(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function recordAudit(Request $request, Sale $sale, string $action, array $changes): bool
    {
        try {
            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'target_id' => null,
                'target_type' => 'sale',
                'entity_id' => $sale->id,
                'action' => $action,
                'changes' => $changes,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return true;
        } catch (\Throwable) {
            // Audit failure must never prevent reading or trigger sale reprocessing.
            return false;
        }
    }
}

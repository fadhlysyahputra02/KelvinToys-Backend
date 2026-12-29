<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\User;
use App\Services\ReturnService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminReturnController extends Controller
{
    public function __construct(private readonly ReturnService $returnService) {}

    public function returnableSales(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = Sale::query()
            ->with(['salesOwner', 'returns', 'items'])
            ->orderByDesc('finalized_at')
            ->orderByDesc('id');

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('sale_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name_snapshot', 'like', "%{$escaped}%");
            });
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'finalized_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);
        $sales = collect($paginator->items());

        $saleItemIds = $sales->flatMap(fn (Sale $s) => $s->items->pluck('id'))->all();
        $returnedBySaleItem = $saleItemIds === []
            ? []
            : SalesReturnItem::query()
                ->whereIn('sale_item_id', $saleItemIds)
                ->selectRaw('sale_item_id, SUM(returned_pieces) as total_returned')
                ->groupBy('sale_item_id')
                ->pluck('total_returned', 'sale_item_id')
                ->all();

        $items = $sales->map(function (Sale $sale) use ($returnedBySaleItem): array {
            $summary = $this->returnService->buildSaleReturnSummary($sale);
            $soldPieces = $sale->items->sum('total_pieces');
            $returnedPieces = $sale->items->sum(fn ($item): int => (int) ($returnedBySaleItem[$item->id] ?? 0));
            $summary['total_sold_pieces'] = (int) $soldPieces;
            $summary['total_returned_pieces'] = (int) $returnedPieces;
            $summary['remaining_returnable_pieces'] = max(0, (int) $soldPieces - (int) $returnedPieces);

            return $summary;
        })->all();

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

    public function returnableSale(int $id): JsonResponse
    {
        $result = $this->returnService->getReturnableSale($id);
        if (isset($result['error'])) {
            return ApiResponse::error(
                $result['error']['code'],
                $result['error']['message'],
                $result['error']['status'],
                $result['error']['details'] ?? []
            );
        }

        return ApiResponse::success($result);
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'min:1'],
            'items.*.return_pieces' => ['required', 'integer', 'min:1'],
        ]);

        $result = $this->returnService->preview($id, $validated['items']);
        if (isset($result['error'])) {
            return ApiResponse::error(
                $result['error']['code'],
                $result['error']['message'],
                $result['error']['status'],
                $result['error']['details'] ?? []
            );
        }

        return ApiResponse::success(['preview' => $result]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:4', 'max:100'],
            'preview_fingerprint' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'min:1'],
            'items.*.return_pieces' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->returnService->postReturn(
            saleId: $id,
            idempotencyKey: (string) $validated['idempotency_key'],
            previewFingerprint: (string) $validated['preview_fingerprint'],
            reason: (string) $validated['reason'],
            notes: $validated['notes'] ?? null,
            requestedItems: $validated['items'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (isset($result['error'])) {
            return ApiResponse::error(
                $result['error']['code'],
                $result['error']['message'],
                $result['error']['status'],
                $result['error']['details'] ?? []
            );
        }

        /** @var SalesReturn $salesReturn */
        $salesReturn = $result['sales_return'];
        $status = $result['idempotent_replay'] ? 200 : 201;

        return ApiResponse::success([
            'sales_return' => $salesReturn->toApiArray(includeCost: true, includeDetails: true),
            'idempotent_replay' => $result['idempotent_replay'],
        ], $status);
    }

    public function refund(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:4', 'max:100'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'cash_amount' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'transfer_amount' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'transfer_reference' => ['nullable', 'string', 'max:128'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->returnService->recordRefund(
            returnId: $id,
            idempotencyKey: (string) $validated['idempotency_key'],
            expectedVersion: (int) $validated['expected_version'],
            cashAmount: (string) $validated['cash_amount'],
            transferAmount: (string) $validated['transfer_amount'],
            transferReference: $validated['transfer_reference'] ?? null,
            notes: $validated['notes'] ?? null,
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (isset($result['error'])) {
            return ApiResponse::error(
                $result['error']['code'],
                $result['error']['message'],
                $result['error']['status'],
                $result['error']['details'] ?? []
            );
        }

        /** @var SalesReturn $salesReturn */
        $salesReturn = $result['sales_return'];

        return ApiResponse::success([
            'sales_return' => $salesReturn->toApiArray(includeCost: true, includeDetails: true),
            'idempotent_replay' => $result['idempotent_replay'],
        ]);
    }

    public function inspect(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:4', 'max:100'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'notes' => ['required', 'string', 'min:3', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sales_return_item_id' => ['required', 'integer', 'min:1'],
            'items.*.sellable_pieces' => ['required', 'integer', 'min:0'],
            'items.*.unsellable_pieces' => ['required', 'integer', 'min:0'],
            'items.*.condition_notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->returnService->inspect(
            returnId: $id,
            idempotencyKey: (string) $validated['idempotency_key'],
            expectedVersion: (int) $validated['expected_version'],
            notes: (string) $validated['notes'],
            items: $validated['items'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (isset($result['error'])) {
            return ApiResponse::error(
                $result['error']['code'],
                $result['error']['message'],
                $result['error']['status'],
                $result['error']['details'] ?? []
            );
        }

        /** @var SalesReturn $salesReturn */
        $salesReturn = $result['sales_return'];

        return ApiResponse::success([
            'sales_return' => $salesReturn->toApiArray(includeCost: true, includeDetails: true),
            'idempotent_replay' => $result['idempotent_replay'],
        ]);
    }

    public function receipt(Request $request, int $id): JsonResponse
    {
        $salesReturn = SalesReturn::query()
            ->with(['sale', 'salesOwner', 'creator', 'items', 'refund'])
            ->find($id);

        if ($salesReturn === null) {
            return ApiResponse::error('RETURN_NOT_FOUND', 'Dokumen retur tidak ditemukan.', 404);
        }

        try {
            AuditLog::query()->create([
                'actor_id' => $request->user()?->id,
                'target_id' => null,
                'target_type' => 'sales_return',
                'entity_id' => $salesReturn->id,
                'action' => 'sales_return.receipt_accessed',
                'changes' => [
                    'return_number' => $salesReturn->return_number,
                    'sale_id' => $salesReturn->sale_id,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Audit failure never blocks reading return receipt.
        }

        $tz = (string) config('invoice.display_timezone', 'Asia/Jakarta');

        $items = $salesReturn->items->values()->map(function (SalesReturnItem $item, int $index): array {
            return [
                'line_number' => $index + 1,
                'item_code' => $item->item_code_snapshot,
                'name' => $item->product_name_snapshot,
                'returned_pieces' => (int) $item->returned_pieces,
                'gross_return_amount' => (string) $item->gross_return_amount,
                'discount_allocated' => (string) $item->discount_allocated,
                'net_refund_amount' => (string) $item->net_refund_amount,
                'sellable_restored_pieces' => (int) $item->sellable_restored_pieces,
                'unsellable_pieces' => (int) $item->unsellable_pieces,
                'pending_inspection_pieces' => $item->remainingPendingPieces(),
            ];
        })->all();

        // Never expose cost/HPP/profit on printable return receipt.
        return ApiResponse::success([
            'document_title' => 'Bukti Retur',
            'store' => [
                'name' => (string) ($salesReturn->store?->name ?? config('invoice.store.name', 'Kelvin Toys')),
                'address' => config('invoice.store.address'),
                'phone' => config('invoice.store.phone'),
            ],
            'return_id' => $salesReturn->id,
            'return_reference' => $salesReturn->return_number,
            'sale_id' => (int) $salesReturn->sale_id,
            'sale_reference' => $salesReturn->sale?->sale_number,
            'order_id' => (int) $salesReturn->order_id,
            'posted_at' => $salesReturn->posted_at?->copy()->setTimezone($tz)->toIso8601String(),
            'display_timezone' => $tz,
            'customer_name' => $salesReturn->customer_name_snapshot,
            'customer_type' => $salesReturn->customer_type,
            'sales_name' => $salesReturn->sales_owner_name_snapshot ?? $salesReturn->salesOwner?->name,
            'processed_by_name' => $salesReturn->creator?->name,
            'reason' => $salesReturn->reason,
            'inspection_status' => $salesReturn->inspection_status,
            'refund_status' => $salesReturn->refund_status,
            'overall_status' => $salesReturn->isOverallCompleted() ? 'completed' : 'open',
            'items' => $items,
            'totals' => [
                'total_returned_pieces' => (int) $salesReturn->total_returned_pieces,
                'gross_return_total' => (string) $salesReturn->gross_return_total,
                'discount_allocated_total' => (string) $salesReturn->discount_allocated_total,
                'refund_due' => (string) $salesReturn->refund_due,
                'refund_paid' => (string) $salesReturn->refund_paid,
                'pending_refund' => $salesReturn->pendingRefundAmount(),
            ],
            'refund' => $salesReturn->refund ? [
                'refund_number' => $salesReturn->refund->refund_number,
                'refund_method' => $salesReturn->refund->refund_method,
                'amount_total' => (string) $salesReturn->refund->amount_total,
                'cash_amount' => (string) $salesReturn->refund->cash_amount,
                'transfer_amount' => (string) $salesReturn->refund->transfer_amount,
                'transfer_reference' => $salesReturn->refund->transfer_reference,
                'settled_at' => $salesReturn->refund->settled_at?->copy()->setTimezone($tz)->toIso8601String(),
            ] : null,
        ]);
    }
}

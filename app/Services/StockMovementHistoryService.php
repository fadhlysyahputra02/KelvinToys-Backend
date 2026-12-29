<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\SalesReturn;
use App\Models\SalesReturnInspection;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\StockReceipt;
use App\Models\WarehouseChecklist;
use App\Models\WarehouseTransferRequest;
use Illuminate\Support\Collection;

/**
 * Presentasi riwayat pergerakan stok sebagai daftar EVENT:
 * pasangan transfer_out/transfer_in satu transfer digabung menjadi
 * satu event type=transfer (bukan dua baris +9/-9 saldo total sama
 * yang membingungkan), event lain satu baris = satu event dengan
 * label Bahasa Indonesia, lokasi dari/ke, aktor, waktu, referensi
 * dokumen (nomor pesanan/retur/penerimaan/dll) dan saldo
 * sebelum/sesudah lokasi terkait.
 *
 * Query daftar (StockMovementController) sudah menyingkirkan baris
 * transfer_in yang punya pasangan transfer_out agar pagination
 * menghitung event, bukan baris; service ini memuat baris pasangannya
 * untuk melengkapi saldo kedua lokasi.
 */
class StockMovementHistoryService
{
    /**
     * @param  Collection<int, StockMovement>  $movements  baris basis per event
     * @return list<array<string, mixed>>
     */
    public function present(Collection $movements, ?int $filteredLocationId = null): array
    {
        $counterparts = $this->transferCounterparts($movements);
        $references = $this->references($movements);
        $transferRequests = $this->transferRequestContexts($movements);

        return $movements
            ->map(fn (StockMovement $movement): array => $movement->toEventArray(
                counterpart: $counterparts[(int) $movement->id] ?? null,
                filteredLocationId: $filteredLocationId,
                reference: $references[(int) $movement->id] ?? null,
                transferRequest: $transferRequests[(int) $movement->id] ?? null,
            ))
            ->values()
            ->all();
    }

    /**
     * Baris pasangan transfer untuk baris basis transfer di halaman
     * ini, dicocokkan lewat pair_group_id, atau (data lama tanpa
     * pair_group) referensi stock_transfer + produk yang sama.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @return array<int, StockMovement> keyed by id baris basis
     */
    private function transferCounterparts(Collection $movements): array
    {
        $transfers = $movements->filter(fn (StockMovement $m): bool => $m->isTransfer());
        if ($transfers->isEmpty()) {
            return [];
        }

        $pairGroupIds = $transfers->pluck('pair_group_id')->filter()->unique()->values();
        $transferIds = $transfers
            ->where('reference_type', 'stock_transfer')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();

        if ($pairGroupIds->isEmpty() && $transferIds->isEmpty()) {
            return [];
        }

        $candidates = StockMovement::withoutGlobalScopes()
            ->with(['product', 'actor', 'stockLocation', 'fromStockLocation', 'toStockLocation'])
            ->whereIn('movement_type', [StockMovement::TYPE_TRANSFER_OUT, StockMovement::TYPE_TRANSFER_IN])
            ->where(function ($query) use ($pairGroupIds, $transferIds): void {
                if ($pairGroupIds->isNotEmpty()) {
                    $query->orWhereIn('pair_group_id', $pairGroupIds);
                }
                if ($transferIds->isNotEmpty()) {
                    $query->orWhere(function ($q) use ($transferIds): void {
                        $q->where('reference_type', 'stock_transfer')
                            ->whereIn('reference_id', $transferIds);
                    });
                }
            })
            ->orderBy('id')
            ->get();

        $result = [];
        foreach ($transfers as $movement) {
            $counterpart = $candidates->first(function (StockMovement $candidate) use ($movement): bool {
                if ((int) $candidate->id === (int) $movement->id
                    || $candidate->movement_type === $movement->movement_type
                    || (int) $candidate->store_id !== (int) $movement->store_id) {
                    return false;
                }
                if ($movement->pair_group_id !== null && $movement->pair_group_id !== '') {
                    return $candidate->pair_group_id === $movement->pair_group_id;
                }

                return $movement->reference_type === 'stock_transfer'
                    && $candidate->reference_type === 'stock_transfer'
                    && (int) $candidate->reference_id === (int) $movement->reference_id
                    && (int) $candidate->product_id === (int) $movement->product_id;
            });
            if ($counterpart !== null) {
                $result[(int) $movement->id] = $counterpart;
            }
        }

        return $result;
    }

    /**
     * Konteks permintaan pindah stok gudang luar per baris basis:
     * event transfer hasil persetujuan (referensi stock_transfer
     * yang dirujuk warehouse_transfer_requests.stock_transfer_id)
     * dan event penolakan (referensi warehouse_transfer_request).
     * Dipakai narasi riwayat menyebut pengaju + peninjau; saldo
     * tujuan saat penolakan dibaca dari audit penolakannya karena
     * baris movement penolakan hanya menyimpan saldo asal.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @return array<int, array<string, mixed>> keyed by id baris basis
     */
    private function transferRequestContexts(Collection $movements): array
    {
        $requestIds = $movements
            ->where('reference_type', 'warehouse_transfer_request')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();
        $transferIds = $movements
            ->where('reference_type', 'stock_transfer')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();
        if ($requestIds->isEmpty() && $transferIds->isEmpty()) {
            return [];
        }

        $storeIds = $movements->pluck('store_id')->filter()->unique()->values();
        $requests = WarehouseTransferRequest::withoutGlobalScopes()
            ->with(['requester', 'reviewer'])
            ->whereIn('store_id', $storeIds)
            ->where(function ($query) use ($requestIds, $transferIds): void {
                if ($requestIds->isNotEmpty()) {
                    $query->orWhereIn('id', $requestIds);
                }
                if ($transferIds->isNotEmpty()) {
                    $query->orWhereIn('stock_transfer_id', $transferIds);
                }
            })
            ->get();
        if ($requests->isEmpty()) {
            return [];
        }

        $rejectedToBalances = AuditLog::withoutGlobalScopes()
            ->whereIn('store_id', $storeIds)
            ->where('target_type', 'warehouse_transfer_request')
            ->where('action', 'warehouse_transfer_request.rejected')
            ->whereIn('entity_id', $requests->pluck('id'))
            ->get()
            ->mapWithKeys(fn (AuditLog $audit): array => [
                (int) $audit->entity_id => isset($audit->changes['to_balance'])
                    ? (int) $audit->changes['to_balance']
                    : null,
            ]);

        $byId = $requests->keyBy(fn (WarehouseTransferRequest $r): int => (int) $r->id);
        $byTransferId = $requests
            ->filter(fn (WarehouseTransferRequest $r): bool => $r->stock_transfer_id !== null)
            ->keyBy(fn (WarehouseTransferRequest $r): int => (int) $r->stock_transfer_id);

        $result = [];
        foreach ($movements as $movement) {
            $request = null;
            if ($movement->reference_type === 'warehouse_transfer_request') {
                $request = $byId->get((int) $movement->reference_id);
            } elseif ($movement->reference_type === 'stock_transfer') {
                $request = $byTransferId->get((int) $movement->reference_id);
            }
            if ($request === null || (int) $request->store_id !== (int) $movement->store_id) {
                continue;
            }

            $result[(int) $movement->id] = [
                'id' => (int) $request->id,
                'status' => $request->status,
                'quantity_pieces' => (int) $request->quantity_pieces,
                'requested_by' => [
                    'id' => (int) $request->requested_by,
                    'name' => $request->requester?->name,
                    'username' => $request->requester?->username,
                ],
                'reviewed_by' => $request->reviewed_by !== null ? [
                    'id' => (int) $request->reviewed_by,
                    'name' => $request->reviewer?->name,
                    'username' => $request->reviewer?->username,
                ] : null,
                'review_reason' => $request->review_reason,
                'to_balance' => $rejectedToBalances->get((int) $request->id),
            ];
        }

        return $result;
    }

    /**
     * Referensi dokumen terperkaya per baris basis:
     * {type, id, label, number, order_id, order_number}. Nomor
     * dokumen dimuat massal per tipe; dokumen yang sudah terhapus
     * tetap tampil sebagai label + id dari referensi movement.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @return array<int, array<string, mixed>|null> keyed by id baris basis
     */
    private function references(Collection $movements): array
    {
        $idsByType = [];
        foreach ($movements as $movement) {
            if ($movement->reference_type !== null && $movement->reference_type !== ''
                && $movement->reference_id !== null && (int) $movement->reference_id > 0) {
                $idsByType[(string) $movement->reference_type][] = (int) $movement->reference_id;
            }
        }
        if ($idsByType === []) {
            return [];
        }

        $numbers = [];
        $orderIds = [];
        $orderNumbers = [];

        foreach ($idsByType as $type => $ids) {
            $ids = array_values(array_unique($ids));
            switch ($type) {
                case 'order':
                    foreach (Order::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'order_number']) as $order) {
                        $numbers[$type][(int) $order->id] = $order->order_number;
                        $orderIds[$type][(int) $order->id] = (int) $order->id;
                        $orderNumbers[$type][(int) $order->id] = $order->order_number;
                    }
                    break;
                case 'warehouse_checklist':
                    $checklists = WarehouseChecklist::withoutGlobalScopes()
                        ->whereIn('id', $ids)
                        ->get(['id', 'order_id']);
                    $orders = Order::withoutGlobalScopes()
                        ->whereIn('id', $checklists->pluck('order_id')->filter()->unique())
                        ->get(['id', 'order_number'])
                        ->keyBy('id');
                    foreach ($checklists as $checklist) {
                        $order = $checklist->order_id !== null ? $orders->get((int) $checklist->order_id) : null;
                        $numbers[$type][(int) $checklist->id] = $order?->order_number;
                        $orderIds[$type][(int) $checklist->id] = $checklist->order_id !== null
                            ? (int) $checklist->order_id
                            : null;
                        $orderNumbers[$type][(int) $checklist->id] = $order?->order_number;
                    }
                    break;
                case 'sales_return':
                    foreach (SalesReturn::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'return_number']) as $return) {
                        $numbers[$type][(int) $return->id] = $return->return_number;
                    }
                    break;
                case 'sales_return_inspection':
                    foreach (SalesReturnInspection::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'inspection_number']) as $inspection) {
                        $numbers[$type][(int) $inspection->id] = $inspection->inspection_number;
                    }
                    break;
                case 'stock_receipt':
                    foreach (StockReceipt::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'receipt_number']) as $receipt) {
                        $numbers[$type][(int) $receipt->id] = $receipt->receipt_number;
                    }
                    break;
                case 'stock_operation':
                    foreach (StockOperation::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'operation_number']) as $operation) {
                        $numbers[$type][(int) $operation->id] = $operation->operation_number;
                    }
                    break;
                case 'stock_location':
                    foreach (StockLocation::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'name']) as $location) {
                        $numbers[$type][(int) $location->id] = $location->name;
                    }
                    break;
            }
        }

        $result = [];
        foreach ($movements as $movement) {
            $type = $movement->reference_type !== null && $movement->reference_type !== ''
                ? (string) $movement->reference_type
                : null;
            $id = $movement->reference_id !== null ? (int) $movement->reference_id : null;
            if ($type === null || $id === null || $id <= 0) {
                $result[(int) $movement->id] = null;

                continue;
            }
            $number = $numbers[$type][$id] ?? null;
            $result[(int) $movement->id] = [
                'type' => $type,
                'id' => $id,
                'label' => StockMovement::labelForReferenceType($type).' '.($number ?? '#'.$id),
                'number' => $number,
                'order_id' => $orderIds[$type][$id] ?? ($type === 'order' ? $id : null),
                'order_number' => $orderNumbers[$type][$id] ?? null,
            ];
        }

        return $result;
    }
}

<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\QtyChangeApproval;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransferOrder;
use App\Models\User;
use App\Support\InventoryBroadcaster;
use Illuminate\Support\Facades\DB;

/**
 * Persetujuan perubahan qty admin gudang.
 *
 * Aturan: berapapun perubahan qty oleh admin gudang wajib disetujui
 * admin utama dulu. Selama pengajuan menunggu, stok belum berubah.
 * Penolakan tidak mengubah stok (transfer kembali ke tahap
 * checklist semula). Persetujuan memeriksa ulang stok/reservasi
 * secara atomik dan menerapkan perubahan tepat sekali.
 */
class QtyApprovalService
{
    public function __construct(
        private readonly StockLocationService $locations,
        private readonly AppNotificationService $notifications,
        private readonly StockTransferOrderService $transfers,
    ) {}

    public function visibleQuery(User $actor)
    {
        $q = QtyChangeApproval::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->with(['stockLocation', 'product', 'requester', 'reviewer']);

        // Admin utama melihat semua pengajuan tokonya; admin gudang
        // hanya pengajuannya sendiri.
        if (! $actor->isAdministrator()) {
            $q->where('requested_by', $actor->id);
        }

        return $q;
    }

    /**
     * Pengajuan koreksi Edit Qty gudang luar. Stok belum berubah
     * sampai admin utama menyetujui.
     */
    public function requestCorrection(
        User $actor,
        StockLocation $location,
        int $productId,
        int $quantityPieces,
        string $reason,
        ?string $ip = null,
        ?string $ua = null,
    ): array {
        return DB::transaction(function () use ($actor, $location, $productId, $quantityPieces, $reason, $ip, $ua): array {
            $product = Product::query()->where('is_active', true)->lockForUpdate()->find($productId);
            if ($product === null) {
                return $this->error('NOT_FOUND', 'Barang tidak ditemukan atau nonaktif.', 404);
            }

            $this->locations->ensureProductRows($product);
            $row = ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('stock_location_id', $location->id)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                return $this->error(
                    'PRODUCT_NOT_IN_STOCK_LOCATION',
                    "Barang {$product->item_code} belum ada di {$location->label()}. Item baru masuk gudang luar lewat Kirim ke Gudang Luar dari Store oleh Admin Utama.",
                    422,
                );
            }
            if ($quantityPieces === 0) {
                return $this->error(
                    'ADMIN_GUDANG_QTY_ZERO_FORBIDDEN',
                    'Admin gudang tidak bisa mengosongkan baris stok menjadi 0. Baris ber-qty minimal disisakan 1 pcs; baris qty 0 hanya boleh dinaikkan.',
                    422,
                    ['quantity_before' => (int) $row->quantity_pieces, 'quantity_pieces' => 0],
                );
            }

            $before = (int) $row->quantity_pieces;
            if ($quantityPieces === $before) {
                return $this->error(
                    'QTY_UNCHANGED',
                    "Qty diajukan sama dengan qty sekarang ({$before} pcs), tidak ada perubahan yang perlu disetujui.",
                    422,
                    ['quantity_before' => $before, 'quantity_pieces' => $quantityPieces],
                );
            }

            $bookedError = $this->bookedError($product, $location, $row, $quantityPieces);
            if ($bookedError !== null) {
                return $bookedError;
            }
            if (mb_strlen(trim($reason)) < 3) {
                return $this->error(
                    'QTY_APPROVAL_REASON_REQUIRED',
                    'Alasan koreksi qty wajib diisi singkat. Pengajuan menunggu persetujuan Admin Utama dan stok belum berubah.',
                    422,
                );
            }

            $pendingKey = "correction:{$actor->store_id}:{$location->id}:{$product->id}";
            if (QtyChangeApproval::withoutGlobalScopes()->where('pending_key', $pendingKey)->exists()) {
                return $this->error(
                    'QTY_APPROVAL_ALREADY_PENDING',
                    "Sudah ada pengajuan perubahan qty {$product->name} ({$product->item_code}) di {$location->label()} yang menunggu persetujuan Admin Utama. Stok belum berubah; tunggu keputusan Admin Utama dulu.",
                    422,
                );
            }

            $approval = QtyChangeApproval::withoutGlobalScopes()->create([
                'store_id' => (int) $actor->store_id,
                'type' => QtyChangeApproval::TYPE_STOCK_CORRECTION,
                'status' => QtyChangeApproval::STATUS_PENDING,
                'stock_location_id' => (int) $location->id,
                'product_id' => (int) $product->id,
                'quantity_before' => $before,
                'quantity_requested' => $quantityPieces,
                'items' => [[
                    'product_id' => (int) $product->id,
                    'product_code' => $product->item_code,
                    'product_name' => $product->name,
                    'quantity_before' => $before,
                    'quantity_requested' => $quantityPieces,
                ]],
                'reason' => trim($reason),
                'requested_by' => (int) $actor->id,
                'pending_key' => $pendingKey,
            ]);

            $this->audit($actor, $approval, 'qty_approval.requested', $ip, $ua);
            $approval->load(['stockLocation', 'product', 'requester', 'reviewer']);
            $delta = $quantityPieces - $before;
            $signed = $delta > 0 ? "+{$delta}" : (string) $delta;
            $this->notifications->notifyAdmins(
                (int) $actor->store_id,
                (int) $actor->id,
                'qty_approval.requested',
                'Persetujuan perubahan qty gudang',
                "{$actor->name} mengajukan koreksi qty {$product->name} ({$product->item_code}) di {$location->label()} dari {$before} menjadi {$quantityPieces} pcs (selisih {$signed}). Alasan: ".trim($reason).'. Stok belum berubah sampai Anda menyetujui di menu Persetujuan Qty.',
                'qty_approval',
                (int) $approval->id,
                '/admin/persetujuan-qty',
                'qty_approval:'.$approval->id.':requested',
            );

            $product->load('stockLocationRows');

            return [
                'approval' => $approval,
                'product' => $product,
                'quantity_before' => $before,
                'quantity_requested' => $quantityPieces,
            ];
        }, 3);
    }

    public function approve(User $actor, int $id, ?string $note = null, ?string $ip = null, ?string $ua = null): array
    {
        return DB::transaction(function () use ($actor, $id, $note, $ip, $ua): array {
            $approval = $this->lockVisible($actor, $id);
            if ($approval === null) {
                return $this->error('NOT_FOUND', 'Pengajuan persetujuan qty tidak ditemukan.', 404);
            }
            if (! $approval->isPending()) {
                return $this->error(
                    'QTY_APPROVAL_ALREADY_REVIEWED',
                    "Pengajuan ini sudah {$approval->statusLabel()} dan tidak bisa diproses lagi.",
                    422,
                    ['status' => $approval->status],
                );
            }
            if ((int) $approval->requested_by === (int) $actor->id) {
                return $this->error(
                    'QTY_APPROVAL_SELF_FORBIDDEN',
                    'Pengajuan perubahan qty tidak boleh disetujui oleh pengajunya sendiri; harus Admin Utama lain.',
                    403,
                );
            }

            $transfer = null;
            if ($approval->type === QtyChangeApproval::TYPE_STOCK_CORRECTION) {
                $result = $this->applyCorrection($actor, $approval, $ip, $ua);
                if (! empty($result['error'])) {
                    return $result;
                }
            } else {
                $result = $this->transfers->executeApprovedChecklist($approval, $actor);
                if (! empty($result['error'])) {
                    return $result;
                }
                $transfer = $result['order'];
            }

            $approval->status = QtyChangeApproval::STATUS_APPROVED;
            $approval->reviewed_by = (int) $actor->id;
            $approval->reviewed_at = now();
            $approval->review_note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $approval->pending_key = null;
            $approval->save();

            $this->audit($actor, $approval, 'qty_approval.approved', $ip, $ua);
            $approval->load(['stockLocation', 'product', 'requester', 'reviewer']);
            $this->notifications->notifyUser(
                (int) $approval->requested_by,
                'qty_approval.approved',
                'Perubahan qty disetujui Admin Utama',
                "{$actor->name} menyetujui pengajuan Anda: {$approval->summary()}. Perubahan qty sudah diterapkan.",
                'qty_approval',
                (int) $approval->id,
                '/gudang/persetujuan-qty',
                'qty_approval:'.$approval->id.':approved',
                (int) $actor->store_id,
            );

            return ['approval' => $approval, 'transfer' => $transfer];
        }, 3);
    }

    public function reject(User $actor, int $id, ?string $note = null, ?string $ip = null, ?string $ua = null): array
    {
        return DB::transaction(function () use ($actor, $id, $note, $ip, $ua): array {
            $approval = $this->lockVisible($actor, $id);
            if ($approval === null) {
                return $this->error('NOT_FOUND', 'Pengajuan persetujuan qty tidak ditemukan.', 404);
            }
            if (! $approval->isPending()) {
                return $this->error(
                    'QTY_APPROVAL_ALREADY_REVIEWED',
                    "Pengajuan ini sudah {$approval->statusLabel()} dan tidak bisa diproses lagi.",
                    422,
                    ['status' => $approval->status],
                );
            }

            $transfer = null;
            if ($approval->stock_transfer_order_id !== null) {
                // Transfer kembali ke tahap checklist semula agar
                // admin gudang bisa checklist ulang dengan qty benar.
                $transfer = StockTransferOrder::withoutGlobalScopes()
                    ->where('store_id', $actor->store_id)
                    ->lockForUpdate()
                    ->find($approval->stock_transfer_order_id);
                if ($transfer !== null && $transfer->status === StockTransferOrder::STATUS_AWAITING_QTY_APPROVAL) {
                    $transfer->status = $approval->type === QtyChangeApproval::TYPE_SUPPLIER_RECEIPT
                        ? StockTransferOrder::STATUS_AWAITING_RECEIPT
                        : StockTransferOrder::STATUS_AWAITING_HANDOVER;
                    $transfer->save();
                }
            }

            $approval->status = QtyChangeApproval::STATUS_REJECTED;
            $approval->reviewed_by = (int) $actor->id;
            $approval->reviewed_at = now();
            $approval->review_note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $approval->pending_key = null;
            $approval->save();

            $this->audit($actor, $approval, 'qty_approval.rejected', $ip, $ua);
            $approval->load(['stockLocation', 'product', 'requester', 'reviewer']);
            $noteText = $approval->review_note !== null ? " Catatan Admin Utama: {$approval->review_note}." : '';
            $this->notifications->notifyUser(
                (int) $approval->requested_by,
                'qty_approval.rejected',
                'Perubahan qty ditolak Admin Utama',
                "{$actor->name} menolak pengajuan Anda: {$approval->summary()}. Stok tidak berubah.{$noteText}",
                'qty_approval',
                (int) $approval->id,
                '/gudang/persetujuan-qty',
                'qty_approval:'.$approval->id.':rejected',
                (int) $actor->store_id,
            );

            return [
                'approval' => $approval,
                'transfer' => $transfer !== null ? $this->transfers->loadOrder($transfer) : null,
            ];
        }, 3);
    }

    /**
     * Terapkan koreksi qty yang disetujui: periksa ulang qty saat
     * ini dan reservasi/hold/mutasi sebelum stok bergerak.
     */
    private function applyCorrection(User $actor, QtyChangeApproval $approval, ?string $ip, ?string $ua): array
    {
        $location = StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->lockForUpdate()
            ->find($approval->stock_location_id);
        $product = Product::withoutGlobalScopes()->lockForUpdate()->find($approval->product_id);
        if ($location === null || $product === null) {
            return $this->error('NOT_FOUND', 'Barang/gudang pengajuan tidak ditemukan.', 404);
        }

        $this->locations->ensureProductRows($product);
        $row = ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('stock_location_id', $location->id)
            ->lockForUpdate()
            ->first();
        if ($row === null) {
            return $this->error('PRODUCT_NOT_IN_STOCK_LOCATION', 'Baris stok barang di gudang ini sudah tidak ada.', 422);
        }

        $before = (int) $approval->quantity_before;
        $target = (int) $approval->quantity_requested;
        $current = (int) $row->quantity_pieces;
        if ($current !== $before) {
            return $this->error(
                'QTY_CHANGED_SINCE_REQUEST',
                "Qty {$product->name} ({$product->item_code}) di {$location->label()} sudah berubah dari {$before} menjadi {$current} pcs sejak diajukan, jadi pengajuan {$before} -> {$target} pcs tidak aman diterapkan. Tolak pengajuan ini lalu minta admin gudang mengajukan ulang dengan qty terbaru.",
                422,
                ['quantity_before' => $before, 'quantity_current' => $current, 'quantity_requested' => $target],
            );
        }
        if ($target === 0) {
            return $this->error('ADMIN_GUDANG_QTY_ZERO_FORBIDDEN', 'Admin gudang tidak bisa mengosongkan baris stok menjadi 0.', 422);
        }
        $bookedError = $this->bookedError($product, $location, $row, $target);
        if ($bookedError !== null) {
            return $bookedError;
        }

        $requester = User::query()->find($approval->requested_by);
        $delta = $target - $before;
        $storeLoc = $this->locations->ensureStoreLocation((int) $actor->store_id);
        $storeEntry = collect($this->locations->availabilityByLocation($product))
            ->firstWhere('location.id', (int) $storeLoc->id);
        $storeQty = (int) ($storeEntry['quantity_pieces'] ?? 0);

        $row->quantity_pieces = $target;
        $row->save();

        $agg = (int) $product->sellable_stock;
        $product->sellable_stock = $agg + $delta;
        $product->has_stock_history = true;
        $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
        $product->version = ((int) $product->version) + 1;
        $product->save();

        StockMovement::query()->create([
            'product_id' => $product->id,
            'stock_location_id' => $location->id,
            'from_stock_location_id' => $delta < 0 ? (int) $location->id : null,
            'to_stock_location_id' => $delta > 0 ? (int) $location->id : null,
            'item_code_snapshot' => $product->item_code,
            'product_name_snapshot' => $product->name,
            'stock_bucket' => StockMovement::BUCKET_SELLABLE,
            'movement_type' => 'external_warehouse_correction',
            'quantity_delta' => $delta,
            'balance_before' => $agg,
            'balance_after' => $agg + $delta,
            'location_balance_before' => $before,
            'location_balance_after' => $target,
            'reserved_before' => (int) $row->reserved_pieces,
            'reserved_after' => (int) $row->reserved_pieces,
            'reference_type' => 'qty_change_approval',
            'reference_id' => (int) $approval->id,
            'actor_id' => (int) $approval->requested_by,
            'notes' => ($requester?->name ?? 'Admin gudang')
                ." mengoreksi stok {$product->name} ({$product->item_code}) di {$location->label()} dari {$before} menjadi {$target} pcs; stok Store tidak berubah. "
                ."Disetujui Admin Utama {$actor->name}. Alasan: {$approval->reason}",
        ]);
        InventoryBroadcaster::dispatchAfterCommit($product->id, (int) $product->inventory_revision, 'external_warehouse_correction');

        AuditLog::query()->create([
            'store_id' => $actor->store_id,
            'actor_id' => $actor->id,
            'target_type' => 'product',
            'entity_id' => $product->id,
            'action' => 'external_warehouse_stock.updated',
            'changes' => [
                'stock_location_id' => (int) $location->id,
                'quantity_before' => $before,
                'quantity_after' => $target,
                'delta_pieces' => $delta,
                'store_quantity_before' => $storeQty,
                'store_quantity_after' => $storeQty,
                'reason' => $approval->reason,
                'qty_approval_id' => (int) $approval->id,
                'requested_by' => (int) $approval->requested_by,
                'approved_by' => (int) $actor->id,
            ],
            'ip_address' => $ip,
            'user_agent' => $ua,
        ]);

        return ['product' => $product];
    }

    private function bookedError(Product $product, StockLocation $location, ProductStockLocation $row, int $quantityPieces): ?array
    {
        $held = $this->locations->heldPiecesAtLocation((int) $product->id, (int) $location->id);
        $booked = (int) $row->reserved_pieces + (int) ($row->transfer_reserved_pieces ?? 0) + $held;
        if ($quantityPieces >= $booked) {
            return null;
        }

        return $this->error(
            'STOCK_LOCATION_QTY_BELOW_BOOKED',
            'Qty tidak boleh di bawah stok ter-reservasi/ter-hold/mutasi di gudang ini.',
            422,
            [
                'reserved_pieces' => (int) $row->reserved_pieces,
                'held_pieces' => $held,
                'transfer_reserved_pieces' => (int) ($row->transfer_reserved_pieces ?? 0),
            ],
        );
    }

    private function lockVisible(User $actor, int $id): ?QtyChangeApproval
    {
        return QtyChangeApproval::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->with(['stockLocation', 'product', 'requester', 'reviewer'])
            ->lockForUpdate()
            ->find($id);
    }

    private function audit(User $actor, QtyChangeApproval $approval, string $action, ?string $ip, ?string $ua): void
    {
        AuditLog::query()->create([
            'store_id' => $actor->store_id,
            'actor_id' => $actor->id,
            'target_type' => 'qty_change_approval',
            'entity_id' => $approval->id,
            'action' => $action,
            'changes' => [
                'type' => $approval->type,
                'status' => $approval->status,
                'stock_location_id' => (int) $approval->stock_location_id,
                'product_id' => $approval->product_id !== null ? (int) $approval->product_id : null,
                'stock_transfer_order_id' => $approval->stock_transfer_order_id !== null
                    ? (int) $approval->stock_transfer_order_id : null,
                'quantity_before' => $approval->quantity_before,
                'quantity_requested' => $approval->quantity_requested,
                'items' => $approval->items,
                'reason' => $approval->reason,
                'review_note' => $approval->review_note,
                'requested_by' => (int) $approval->requested_by,
                'reviewed_by' => $approval->reviewed_by !== null ? (int) $approval->reviewed_by : null,
            ],
            'ip_address' => $ip,
            'user_agent' => $ua,
        ]);
    }

    private function error(string $code, string $message, int $status, array $details = []): array
    {
        return ['error' => [$code, $message, $status, $details]];
    }
}

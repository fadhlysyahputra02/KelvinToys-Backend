<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Models\WarehouseChecklistItem;
use Illuminate\Support\Facades\DB;

/**
 * Checklist pengambilan barang gudang.
 *
 * Pesanan yang masuk checklist: yang sudah terkonfirmasi sales/admin
 * (confirmed, stok sudah ter-reservasi) dan yang sudah final/lunas
 * (finalized, pembayaran terkonfirmasi admin). Draft belum pasti dan
 * cancelled tidak pernah masuk. Checklist selesai tetap tersimpan;
 * pesanan confirmed yang checklistnya sudah selesai lalu difinalisasi
 * tidak muncul lagi sebagai pekerjaan baru.
 *
 * State tersimpan di backend (warehouse_checklists + items) agar
 * konsisten antar perangkat. Snapshot item diselaraskan ulang setiap
 * checklist dibuka/diubah: revisi pesanan confirmed yang mengubah
 * qty/satuan mereset centang item terkait, dan bila checklist sudah
 * selesai, revisi membukanya kembali (audit tercatat).
 *
 * Hanya role gudang yang boleh mencentang/menyelesaikan/membuka lagi;
 * admin hanya melihat (ditegakkan di route). Semua query terikat
 * store_id lewat global scope BelongsToStore + cek eksplisit toko aktor.
 */
class WarehouseChecklistService
{
    /** @var list<string> */
    public const ELIGIBLE_ORDER_STATUSES = [
        Order::STATUS_CONFIRMED,
        Order::STATUS_FINALIZED,
    ];

    public function __construct(
        private readonly AppNotificationService $notifications,
    ) {}

    public static function isEligible(Order $order): bool
    {
        return in_array($order->status, self::ELIGIBLE_ORDER_STATUSES, true);
    }

    /**
     * Buat/selaraskan checklist untuk pesanan eligible. Mengembalikan
     * checklist dengan items.checker + completer termuat, atau null bila
     * pesanan tidak eligible.
     */
    public function ensureForOrder(Order $order, ?User $actor = null): ?WarehouseChecklist
    {
        if (! self::isEligible($order)) {
            return null;
        }

        return DB::transaction(function () use ($order, $actor): WarehouseChecklist {
            $lockedOrder = Order::query()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($order->id);

            $checklist = WarehouseChecklist::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($checklist === null) {
                $checklist = WarehouseChecklist::query()->create([
                    'store_id' => $lockedOrder->store_id,
                    'order_id' => $lockedOrder->id,
                    'status' => WarehouseChecklist::STATUS_PENDING,
                ]);
            }

            $this->syncItems($lockedOrder, $checklist, $actor);

            return $this->loadDetail($checklist);
        }, 3);
    }

    /**
     * Centang/batalkan centang satu item. Idempoten: mengeset nilai yang
     * sama tidak menulis audit baru.
     *
     * @return array<string, mixed>
     */
    public function setItemChecked(
        int $orderId,
        int $itemId,
        bool $isChecked,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($orderId, $itemId, $isChecked, $actor, $ipAddress, $userAgent): array {
            $order = Order::query()->with('items')->lockForUpdate()->find($orderId);
            if ($order === null || (int) $order->store_id !== (int) $actor->store_id) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }
            if (! self::isEligible($order)) {
                return $this->error(
                    'ORDER_NOT_ELIGIBLE',
                    'Checklist gudang hanya untuk pesanan terkonfirmasi atau final/lunas.',
                    422,
                    ['order_status' => $order->status],
                );
            }

            $checklist = $this->ensureLocked($order, $actor);

            if ($checklist->isCompleted()) {
                return $this->error(
                    'CHECKLIST_COMPLETED',
                    'Checklist sudah selesai. Buka lagi checklist bila perlu mengubah centang.',
                    422,
                );
            }

            $item = $checklist->items()->lockForUpdate()->find($itemId);
            if ($item === null) {
                return $this->error('NOT_FOUND', 'Item checklist tidak ditemukan.', 404);
            }

            if ((bool) $item->is_checked === $isChecked) {
                return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => true];
            }

            $item->is_checked = $isChecked;
            $item->checked_by = $isChecked ? $actor->id : null;
            $item->checked_at = $isChecked ? now() : null;
            $item->save();

            $this->refreshStatus($checklist);

            AuditLog::query()->create([
                'store_id' => $order->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'warehouse_checklist',
                'entity_id' => $checklist->id,
                'action' => $isChecked ? 'warehouse_checklist.item_checked' : 'warehouse_checklist.item_unchecked',
                'changes' => [
                    'order_id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'item_id' => (int) $item->id,
                    'product_id' => (int) $item->product_id,
                    'item_code_snapshot' => $item->item_code_snapshot,
                    'input_quantity' => (int) $item->input_quantity,
                    'input_unit' => $item->input_unit,
                    'total_pieces' => (int) $item->total_pieces,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => false];
        }, 3);
    }

    /**
     * Tandai checklist selesai. Semua item wajib tercentang; memanggil
     * ulang saat sudah selesai adalah idempoten (tanpa audit/notifikasi
     * baru).
     *
     * @return array<string, mixed>
     */
    public function complete(
        int $orderId,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($orderId, $actor, $ipAddress, $userAgent): array {
            $order = Order::query()->with(['items', 'owner'])->lockForUpdate()->find($orderId);
            if ($order === null || (int) $order->store_id !== (int) $actor->store_id) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }
            if (! self::isEligible($order)) {
                return $this->error(
                    'ORDER_NOT_ELIGIBLE',
                    'Checklist gudang hanya untuk pesanan terkonfirmasi atau final/lunas.',
                    422,
                    ['order_status' => $order->status],
                );
            }

            $checklist = $this->ensureLocked($order, $actor);

            if ($checklist->isCompleted()) {
                return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => true];
            }

            $total = $checklist->items()->count();
            $checked = $checklist->items()->where('is_checked', true)->count();

            if ($total === 0) {
                return $this->error('CHECKLIST_EMPTY', 'Pesanan tidak memiliki item untuk dicek.', 422);
            }
            if ($checked < $total) {
                return $this->error(
                    'CHECKLIST_INCOMPLETE',
                    'Semua item harus dicentang sudah diambil sebelum checklist ditandai selesai.',
                    422,
                    ['checked_items' => $checked, 'total_items' => $total],
                );
            }

            $checklist->status = WarehouseChecklist::STATUS_COMPLETED;
            $checklist->completed_by = $actor->id;
            $checklist->completed_at = now();
            $checklist->save();

            AuditLog::query()->create([
                'store_id' => $order->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'warehouse_checklist',
                'entity_id' => $checklist->id,
                'action' => 'warehouse_checklist.completed',
                'changes' => [
                    'order_id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->status,
                    'total_items' => $total,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $dedupeSuffix = $checklist->completed_at->timestamp;
            $body = "Checklist gudang pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
                ."selesai dicek oleh {$actor->name} ({$total} item).";

            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_checklist.completed',
                title: 'Checklist gudang selesai',
                body: $body,
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/checklist-gudang/{$order->id}",
                dedupeKey: "warehouse_checklist:{$order->id}:completed:{$dedupeSuffix}",
            );

            $ownerPrefix = $order->owner?->isAdministrator() ? '/admin' : '/sales';
            $this->notifications->notifySalesOwner(
                salesOwnerId: (int) $order->owner_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_checklist.completed',
                title: 'Barang pesanan selesai dicek gudang',
                body: $body,
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "{$ownerPrefix}/pesanan/{$order->id}",
                dedupeKey: "warehouse_checklist:{$order->id}:completed:{$dedupeSuffix}",
                storeId: (int) $order->store_id,
            );

            return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => false];
        }, 3);
    }

    /**
     * Buka lagi checklist yang sudah selesai (mis. salah centang).
     * Idempoten bila belum selesai.
     *
     * @return array<string, mixed>
     */
    public function reopen(
        int $orderId,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return DB::transaction(function () use ($orderId, $actor, $ipAddress, $userAgent): array {
            $order = Order::query()->with('items')->lockForUpdate()->find($orderId);
            if ($order === null || (int) $order->store_id !== (int) $actor->store_id) {
                return $this->error('NOT_FOUND', 'Pesanan tidak ditemukan.', 404);
            }
            if (! self::isEligible($order)) {
                return $this->error(
                    'ORDER_NOT_ELIGIBLE',
                    'Checklist gudang hanya untuk pesanan terkonfirmasi atau final/lunas.',
                    422,
                    ['order_status' => $order->status],
                );
            }

            $checklist = $this->ensureLocked($order, $actor);

            if (! $checklist->isCompleted()) {
                return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => true];
            }

            $previousCompletedBy = $checklist->completed_by;
            $previousCompletedAt = $checklist->completed_at?->toIso8601String();
            $checklist->completed_by = null;
            $checklist->completed_at = null;
            $checklist->status = WarehouseChecklist::STATUS_IN_PROGRESS;
            $checklist->save();
            $this->refreshStatus($checklist);

            AuditLog::query()->create([
                'store_id' => $order->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'warehouse_checklist',
                'entity_id' => $checklist->id,
                'action' => 'warehouse_checklist.reopened',
                'changes' => [
                    'order_id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'previous_completed_by' => $previousCompletedBy,
                    'previous_completed_at' => $previousCompletedAt,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_checklist.reopened',
                title: 'Checklist gudang dibuka lagi',
                body: "Checklist gudang pesanan {$order->order_number} dibuka lagi oleh {$actor->name}.",
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/checklist-gudang/{$order->id}",
                dedupeKey: 'warehouse_checklist:'.$order->id.':reopened:'.now()->timestamp,
            );

            return ['checklist' => $this->loadDetail($checklist), 'order' => $order, 'idempotent_replay' => false];
        }, 3);
    }

    /**
     * Ringkasan checklist satu pesanan untuk daftar (tanpa item).
     * Tanpa harga/total pesanan: gudang tidak perlu melihat nilai uang.
     *
     * @return array<string, mixed>
     */
    public function summaryArray(Order $order, ?WarehouseChecklist $checklist): array
    {
        $total = $checklist !== null
            ? (int) ($checklist->items_count ?? $checklist->items()->count())
            : (int) ($order->items_count ?? $order->items()->count());
        $checked = $checklist !== null
            ? (int) ($checklist->checked_items_count ?? $checklist->items()->where('is_checked', true)->count())
            : 0;

        return [
            'order_id' => (int) $order->id,
            'order_number' => $order->order_number,
            'order_status' => $order->status,
            'customer_name_snapshot' => $order->customer_name_snapshot,
            'sales_owner' => $order->relationLoaded('owner') && $order->owner ? [
                'id' => (int) $order->owner->id,
                'name' => $order->owner->name,
                'username' => $order->owner->username,
            ] : ['id' => (int) $order->owner_id],
            'sale_id' => $order->relationLoaded('sale') ? $order->sale?->id : null,
            'sale_number' => $order->relationLoaded('sale') ? $order->sale?->sale_number : null,
            'confirmed_at' => $order->confirmed_at?->toIso8601String(),
            'finalized_at' => $order->finalized_at?->toIso8601String(),
            'checklist' => [
                'id' => $checklist?->id !== null ? (int) $checklist->id : null,
                'status' => $checklist?->status ?? WarehouseChecklist::STATUS_PENDING,
                'total_items' => $total,
                'checked_items' => $checked,
                'completed_by' => $checklist !== null && $checklist->relationLoaded('completer') && $checklist->completer ? [
                    'id' => (int) $checklist->completer->id,
                    'name' => $checklist->completer->name,
                    'username' => $checklist->completer->username,
                ] : ($checklist?->completed_by !== null ? ['id' => (int) $checklist->completed_by] : null),
                'completed_at' => $checklist?->completed_at?->toIso8601String(),
            ],
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Detail checklist + item untuk halaman detail gudang/admin.
     *
     * @return array<string, mixed>
     */
    public function detailArray(Order $order, WarehouseChecklist $checklist): array
    {
        $checklist->loadMissing(['items.checker', 'completer']);
        $order->loadMissing(['owner', 'sale:id,order_id,sale_number']);

        $summary = $this->summaryArray($order, $checklist);
        $summary['checklist']['total_items'] = $checklist->items->count();
        $summary['checklist']['checked_items'] = $checklist->items->where('is_checked', true)->count();
        $summary['items'] = $checklist->items
            ->map(fn (WarehouseChecklistItem $item): array => $item->toApiArray())
            ->all();
        $summary['notes'] = $order->notes;

        return $summary;
    }

    /**
     * ensure + sync di dalam transaksi pemanggil yang sudah mengunci
     * baris pesanan.
     */
    private function ensureLocked(Order $order, ?User $actor): WarehouseChecklist
    {
        $checklist = WarehouseChecklist::query()
            ->where('order_id', $order->id)
            ->lockForUpdate()
            ->first();

        if ($checklist === null) {
            $checklist = WarehouseChecklist::query()->create([
                'store_id' => $order->store_id,
                'order_id' => $order->id,
                'status' => WarehouseChecklist::STATUS_PENDING,
            ]);
        }

        $this->syncItems($order, $checklist, $actor);

        return $checklist;
    }

    private function syncItems(Order $order, WarehouseChecklist $checklist, ?User $actor): void
    {
        $orderItems = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $existingByProduct = $checklist->items()->lockForUpdate()->get()->keyBy('product_id');
        $seenProductIds = [];
        $changed = false;

        foreach ($orderItems as $orderItem) {
            $productId = (int) $orderItem->product_id;
            $seenProductIds[] = $productId;
            /** @var WarehouseChecklistItem|null $existing */
            $existing = $existingByProduct->get($productId);

            if ($existing === null) {
                WarehouseChecklistItem::query()->create([
                    'store_id' => $order->store_id,
                    'warehouse_checklist_id' => $checklist->id,
                    'order_item_id' => $orderItem->id,
                    'product_id' => $productId,
                    'item_code_snapshot' => $orderItem->item_code_snapshot,
                    'product_name_snapshot' => $orderItem->product_name_snapshot,
                    'input_quantity' => (int) $orderItem->input_quantity,
                    'input_unit' => $orderItem->input_unit,
                    'snapshot_pieces_per_box' => (int) $orderItem->snapshot_pieces_per_box,
                    'total_pieces' => (int) $orderItem->total_pieces,
                    'is_checked' => false,
                ]);
                $changed = true;

                continue;
            }

            $snapshotChanged = (int) $existing->input_quantity !== (int) $orderItem->input_quantity
                || $existing->input_unit !== $orderItem->input_unit
                || (int) $existing->snapshot_pieces_per_box !== (int) $orderItem->snapshot_pieces_per_box
                || (int) $existing->total_pieces !== (int) $orderItem->total_pieces
                || $existing->item_code_snapshot !== $orderItem->item_code_snapshot
                || $existing->product_name_snapshot !== $orderItem->product_name_snapshot;

            if ($snapshotChanged) {
                // Qty/satuan berubah karena revisi: centang lama tidak
                // lagi membuktikan qty baru sudah diambil.
                $existing->fill([
                    'order_item_id' => $orderItem->id,
                    'item_code_snapshot' => $orderItem->item_code_snapshot,
                    'product_name_snapshot' => $orderItem->product_name_snapshot,
                    'input_quantity' => (int) $orderItem->input_quantity,
                    'input_unit' => $orderItem->input_unit,
                    'snapshot_pieces_per_box' => (int) $orderItem->snapshot_pieces_per_box,
                    'total_pieces' => (int) $orderItem->total_pieces,
                    'is_checked' => false,
                    'checked_by' => null,
                    'checked_at' => null,
                ])->save();
                $changed = true;
            } elseif ((int) $existing->order_item_id !== (int) $orderItem->id) {
                $existing->order_item_id = $orderItem->id;
                $existing->save();
            }
        }

        foreach ($existingByProduct as $productId => $existing) {
            if (! in_array((int) $productId, $seenProductIds, true)) {
                $existing->delete();
                $changed = true;
            }
        }

        if ($changed && $checklist->isCompleted()) {
            $previousCompletedBy = $checklist->completed_by;
            $previousCompletedAt = $checklist->completed_at?->toIso8601String();
            $checklist->completed_by = null;
            $checklist->completed_at = null;
            $checklist->status = WarehouseChecklist::STATUS_IN_PROGRESS;
            $checklist->save();

            AuditLog::query()->create([
                'store_id' => $order->store_id,
                'actor_id' => $actor?->id,
                'target_type' => 'warehouse_checklist',
                'entity_id' => $checklist->id,
                'action' => 'warehouse_checklist.reopened_by_revision',
                'changes' => [
                    'order_id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'previous_completed_by' => $previousCompletedBy,
                    'previous_completed_at' => $previousCompletedAt,
                ],
            ]);
        }

        $this->refreshStatus($checklist);
    }

    private function refreshStatus(WarehouseChecklist $checklist): void
    {
        if ($checklist->isCompleted()) {
            return;
        }

        $checked = $checklist->items()->where('is_checked', true)->count();
        $status = $checked > 0
            ? WarehouseChecklist::STATUS_IN_PROGRESS
            : WarehouseChecklist::STATUS_PENDING;

        if ($checklist->status !== $status) {
            $checklist->status = $status;
            $checklist->save();
        }
    }

    private function loadDetail(WarehouseChecklist $checklist): WarehouseChecklist
    {
        return $checklist->load(['items.checker', 'completer']);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function error(string $code, string $message, int $status, array $details = []): array
    {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
                'status' => $status,
                'details' => $details,
            ],
        ];
    }
}

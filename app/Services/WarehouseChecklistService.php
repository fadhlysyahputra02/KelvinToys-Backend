<?php

namespace App\Services;

use App\Events\WarehouseChecklistChanged;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItemStockAllocation;
use App\Models\StockLocation;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Models\WarehouseChecklistItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checklist pengambilan barang per lokasi ambil.
 *
 * Satu pesanan confirmed/finalized bisa punya beberapa checklist:
 * satu untuk lokasi store dan satu untuk tiap gudang luar yang
 * kebagian alokasi. Item checklist hanya berisi qty alokasi di lokasi
 * tersebut, dengan keterangan lokasi "Stock Gudang Store" / "Stock
 * Gudang Luar {nama}".
 *
 * Otorisasi: admin utama boleh checklist barang setiap sales order di
 * SEMUA lokasi; admin_gudang hanya item alokasi gudang luar yang
 * ditugaskan kepadanya (belum terikat = tidak bisa checklist sama
 * sekali). Role gudang lama (warehouse) sudah dihapus.
 *
 * Stok fisik lokasi hanya berkurang setelah checklist lokasi itu
 * lengkap terkonfirmasi (complete), tepat sekali dan idempoten —
 * membuka lagi lalu menyelesaikan ulang tidak mengurangi lagi, dan
 * finalisasi/invoice tidak mengurangi stok. Sebelum lengkap,
 * reservasi alokasi menahan ketersediaan agar tidak oversell.
 *
 * Snapshot item diselaraskan ulang setiap checklist dibuka/diubah dari
 * alokasi pesanan terkini: revisi yang mengubah qty alokasi di lokasi
 * itu mereset centang item terkait, dan checklist selesai yang
 * itemnya berubah dibuka kembali (audit tercatat). Pesanan lama tanpa
 * alokasi (dibuat manual di luar alur order) diperlakukan seluruhnya
 * dari lokasi store.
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
        private readonly StockLocationService $stockLocations,
    ) {}

    public static function isEligible(Order $order): bool
    {
        return in_array($order->status, self::ELIGIBLE_ORDER_STATUSES, true);
    }

    /**
     * Lokasi yang boleh dilihat aktor: admin utama semua lokasi
     * store-nya, admin_gudang hanya gudang luar yang ditugaskan
     * kepadanya (belum terikat = tidak ada lokasi). Akses sales saja
     * tidak memberi lokasi checklist.
     *
     * @return list<int>|null null = semua lokasi
     */
    public function visibleLocationIds(User $actor): ?array
    {
        if ($actor->isAdministrator()) {
            return null;
        }

        if ($actor->isAdminGudang() && $actor->stock_location_id !== null) {
            return [(int) $actor->stock_location_id];
        }

        return [];
    }

    /**
     * Admin utama boleh memutasi checklist semua lokasi; admin_gudang
     * hanya gudang luarnya sendiri.
     */
    public function canMutateLocation(User $actor, int $locationId): bool
    {
        if ($actor->isAdministrator()) {
            return true;
        }

        return $actor->isAdminGudang()
            && $actor->stock_location_id !== null
            && (int) $actor->stock_location_id === $locationId;
    }

    /**
     * Admin gudang yang belum ditugaskan gudang luar oleh admin utama.
     */
    public function isUnboundAdminGudang(User $actor): bool
    {
        return ! $actor->isAdministrator()
            && $actor->isAdminGudang()
            && $actor->stock_location_id === null;
    }

    /**
     * Buat/selaraskan checklist semua lokasi ambil pesanan eligible.
     * Mengembalikan checklist yang terlihat aktor (admin: semua),
     * terurut store dulu lalu gudang luar urut dibuat; koleksi kosong
     * bila pesanan tidak eligible atau tidak ada alokasi di lokasi aktor.
     *
     * @return Collection<int, WarehouseChecklist>
     */
    public function ensureForOrder(Order $order, ?User $actor = null): Collection
    {
        if (! self::isEligible($order)) {
            return collect();
        }

        $checklists = DB::transaction(function () use ($order, $actor): Collection {
            $lockedOrder = Order::query()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($order->id);

            $groups = $this->allocationGroups($lockedOrder);
            $involvedLocationIds = array_keys($groups);

            $existing = WarehouseChecklist::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('stock_location_id');

            // Checklist lokasi yang tidak lagi kebagian alokasi (mis.
            // revisi memindahkan qty) dibuang beserta itemnya.
            foreach ($existing as $locationId => $checklist) {
                if (! in_array((int) $locationId, $involvedLocationIds, true)) {
                    $checklist->items()->delete();
                    $checklist->delete();
                    $existing->forget($locationId);
                }
            }

            $result = collect();
            foreach ($groups as $locationId => $group) {
                /** @var WarehouseChecklist|null $checklist */
                $checklist = $existing->get($locationId);
                if ($checklist === null) {
                    $checklist = WarehouseChecklist::query()->create([
                        'store_id' => $lockedOrder->store_id,
                        'order_id' => $lockedOrder->id,
                        'stock_location_id' => $locationId,
                        'status' => WarehouseChecklist::STATUS_PENDING,
                    ]);
                }

                $this->syncItems($lockedOrder, $checklist, $group['items'], $actor);
                $checklist->setRelation('stockLocation', $group['location']);
                $result->push($this->loadDetail($checklist));
            }

            return $result;
        }, 3);

        if ($actor !== null) {
            $visible = $this->visibleLocationIds($actor);
            if ($visible !== null) {
                $checklists = $checklists
                    ->filter(fn (WarehouseChecklist $c): bool => in_array((int) $c->stock_location_id, $visible, true))
                    ->values();
            }
        }

        return $checklists;
    }

    /**
     * Centang/batalkan centang satu item checklist lokasi aktor.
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

            $checklists = $this->ensureForOrder($order, $actor);
            $checklist = $checklists->first(
                fn (WarehouseChecklist $c): bool => $c->items->contains('id', $itemId)
            );
            if ($checklist === null) {
                return $this->error('NOT_FOUND', 'Item checklist tidak ditemukan di lokasi gudang Anda.', 404);
            }
            if (! $this->canMutateLocation($actor, (int) $checklist->stock_location_id)) {
                return $this->error('FORBIDDEN', 'Anda hanya bisa mengubah checklist gudang lokasi Anda.', 403);
            }
            if ($checklist->isCompleted()) {
                return $this->error(
                    'CHECKLIST_COMPLETED',
                    'Checklist sudah selesai. Buka lagi checklist bila perlu mengubah centang.',
                    422,
                );
            }

            /** @var WarehouseChecklistItem $item */
            $item = $checklist->items->firstWhere('id', $itemId);
            if ((bool) $item->is_checked === $isChecked) {
                return ['checklists' => $checklists, 'order' => $order, 'idempotent_replay' => true];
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
                    'stock_location_id' => (int) $checklist->stock_location_id,
                    'location_label' => $checklist->stockLocation?->label(),
                    'item_id' => (int) $item->id,
                    'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                    'item_code_snapshot' => $item->item_code_snapshot,
                    'input_quantity' => (int) $item->input_quantity,
                    'input_unit' => $item->input_unit,
                    'total_pieces' => (int) $item->total_pieces,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
            $this->broadcastChecklistChanged(
                $order,
                $checklist,
                $isChecked ? 'item_checked' : 'item_unchecked',
                $actor,
            );

            return [
                'checklists' => $this->ensureForOrder($order, $actor),
                'order' => $order,
                'idempotent_replay' => false,
            ];
        }, 3);
    }

    /**
     * Tandai checklist satu lokasi selesai (admin utama: lokasi mana
     * pun; admin_gudang: gudang luarnya). Semua item lokasi itu wajib
     * tercentang; lokasi lain tidak ikut selesai/berkurang stoknya. Semua item lokasi itu
     * wajib tercentang; lokasi lain tidak ikut selesai.
     *
     * @return array<string, mixed>
     */
    public function complete(
        int $orderId,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?int $stockLocationId = null,
    ): array {
        return DB::transaction(function () use ($orderId, $actor, $ipAddress, $userAgent, $stockLocationId): array {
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

            $checklist = $this->targetChecklist($order, $actor, $stockLocationId);
            if ($checklist === null) {
                return $this->targetNotFoundError($order, $actor, $stockLocationId);
            }

            if ($checklist->isCompleted()) {
                // Checklist yang sudah selesai sebelum aturan
                // pengurangan stok berlaku (pesanan confirmed, stok
                // belum berkurang): complete() ulang menjalankan
                // pengurangannya tepat sekali. Bila stok sudah
                // berkurang, ini replay idempoten murni.
                if ($checklist->stock_deducted_at === null) {
                    $deduction = $this->stockLocations->deductChecklistAllocations($order, $checklist, $actor);
                    $this->auditStockDeducted($order, $checklist, $actor, $deduction, $ipAddress, $userAgent);
                    $this->notifyLowStock($order, $deduction);
                    $this->broadcastChecklistChanged($order, $checklist, 'stock_deducted', $actor);

                    return [
                        'checklists' => $this->ensureForOrder($order, $actor),
                        'order' => $order,
                        'idempotent_replay' => false,
                        'stock_deduction' => $this->deductionSummary($deduction),
                    ];
                }

                return [
                    'checklists' => $this->ensureForOrder($order, $actor),
                    'order' => $order,
                    'idempotent_replay' => true,
                    'stock_deduction' => [
                        'deducted_pieces' => 0,
                        'already_deducted' => true,
                        'movements' => [],
                    ],
                ];
            }

            $total = $checklist->items()->count();
            $checked = $checklist->items()->where('is_checked', true)->count();

            if ($total === 0) {
                return $this->error('CHECKLIST_EMPTY', 'Pesanan tidak memiliki item untuk dicek di lokasi ini.', 422);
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

            // Checklist lokasi ini lengkap terkonfirmasi: stok fisik
            // lokasi ini berkurang sekarang, tepat sekali. Lokasi
            // lain tidak ikut berkurang sampai checklist-nya lengkap.
            $deduction = $this->stockLocations->deductChecklistAllocations($order, $checklist, $actor);
            $this->notifyLowStock($order, $deduction);

            $locationLabel = $checklist->stockLocation?->label() ?? 'Stock Gudang Store';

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
                    'stock_location_id' => (int) $checklist->stock_location_id,
                    'location_label' => $locationLabel,
                    'total_items' => $total,
                    'stock_deducted_pieces' => $deduction['deducted_pieces'],
                    'stock_already_deducted' => $deduction['already_deducted'],
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
            $this->broadcastChecklistChanged($order, $checklist, 'completed', $actor);

            $dedupeSuffix = $checklist->id.':'.$checklist->completed_at->timestamp;
            $body = "Checklist {$locationLabel} pesanan {$order->order_number} untuk {$order->customer_name_snapshot} "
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

            return [
                'checklists' => $this->ensureForOrder($order, $actor),
                'order' => $order,
                'idempotent_replay' => false,
                'stock_deduction' => $this->deductionSummary($deduction),
            ];
        }, 3);
    }

    /**
     * Buka lagi checklist lokasi yang sudah selesai. Admin utama
     * semua lokasi, admin_gudang hanya gudang luarnya. Stok yang
     * sudah berkurang TIDAK kembali saat dibuka lagi; menyelesaikan
     * ulang tidak mengurangi lagi (idempoten).
     *
     * @return array<string, mixed>
     */
    public function reopen(
        int $orderId,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?int $stockLocationId = null,
    ): array {
        return DB::transaction(function () use ($orderId, $actor, $ipAddress, $userAgent, $stockLocationId): array {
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

            $checklist = $this->targetChecklist($order, $actor, $stockLocationId);
            if ($checklist === null) {
                return $this->targetNotFoundError($order, $actor, $stockLocationId);
            }

            if (! $checklist->isCompleted()) {
                return [
                    'checklists' => $this->ensureForOrder($order, $actor),
                    'order' => $order,
                    'idempotent_replay' => true,
                ];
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
                    'stock_location_id' => (int) $checklist->stock_location_id,
                    'location_label' => $checklist->stockLocation?->label(),
                    'previous_completed_by' => $previousCompletedBy,
                    'previous_completed_at' => $previousCompletedAt,
                    'stock_deducted_at' => $checklist->stock_deducted_at?->toIso8601String(),
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
            $this->broadcastChecklistChanged($order, $checklist, 'reopened', $actor);

            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_checklist.reopened',
                title: 'Checklist gudang dibuka lagi',
                body: "Checklist {$checklist->stockLocation?->label()} pesanan {$order->order_number} dibuka lagi oleh {$actor->name}.",
                targetType: 'order',
                targetId: (int) $order->id,
                targetPath: "/admin/checklist-gudang/{$order->id}",
                dedupeKey: 'warehouse_checklist:'.$checklist->id.':reopened:'.now()->timestamp,
            );

            return [
                'checklists' => $this->ensureForOrder($order, $actor),
                'order' => $order,
                'idempotent_replay' => false,
            ];
        }, 3);
    }

    /**
     * Ringkasan checklist satu pesanan untuk daftar. Field `checklist`
     * adalah agregat lokasi yang terlihat aktor (kompatibel frontend
     * lama); `checklists` rincian per lokasi.
     *
     * @param  Collection<int, WarehouseChecklist>  $checklists
     * @return array<string, mixed>
     */
    public function summaryArray(Order $order, Collection $checklists, ?User $actor = null): array
    {
        $groups = $checklists->map(fn (WarehouseChecklist $c): array => $this->groupSummary($c, $actor))->all();
        $total = (int) collect($groups)->sum('total_items');
        $checked = (int) collect($groups)->sum('checked_items');
        $allCompleted = $groups !== []
            && collect($groups)->every(fn (array $g): bool => $g['status'] === WarehouseChecklist::STATUS_COMPLETED);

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
                'id' => count($groups) === 1 ? $groups[0]['id'] : null,
                'status' => $allCompleted
                    ? WarehouseChecklist::STATUS_COMPLETED
                    : ($checked > 0 ? WarehouseChecklist::STATUS_IN_PROGRESS : WarehouseChecklist::STATUS_PENDING),
                'total_items' => $total,
                'checked_items' => $checked,
                'completed_by' => count($groups) === 1 ? $groups[0]['completed_by'] : null,
                'completed_at' => $allCompleted
                    ? collect($groups)->max('completed_at')
                    : null,
                'stock_deducted' => $groups !== []
                    && collect($groups)->every(fn (array $g): bool => $g['stock_deducted']),
                'stock_deducted_at' => collect($groups)->max('stock_deducted_at'),
            ],
            'checklists' => $groups,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Detail checklist berkelompok per lokasi ambil. `items` adalah
     * gabungan item lokasi terlihat aktor (kompatibel frontend lama);
     * `groups` memisahkannya per lokasi dengan keterangan label.
     *
     * @param  Collection<int, WarehouseChecklist>  $checklists
     * @return array<string, mixed>
     */
    public function detailArray(Order $order, Collection $checklists, ?User $actor = null): array
    {
        $order->loadMissing(['owner', 'sale:id,order_id,sale_number']);

        $summary = $this->summaryArray($order, $checklists, $actor);
        $summary['groups'] = $checklists->map(function (WarehouseChecklist $checklist) use ($actor): array {
            $checklist->loadMissing(['items.checker', 'completer', 'deductor', 'stockLocation']);
            $location = $checklist->stockLocation;

            return [
                'location' => [
                    'id' => $location !== null ? (int) $location->id : (int) $checklist->stock_location_id,
                    'name' => $location?->name,
                    'type' => $location?->type,
                    'label' => $location?->label(),
                ],
                'checklist' => $this->groupSummary($checklist, $actor),
                'items' => $checklist->items
                    ->map(fn (WarehouseChecklistItem $item): array => $item->toApiArray())
                    ->all(),
            ];
        })->all();
        $summary['items'] = collect($summary['groups'])
            ->flatMap(fn (array $group): array => $group['items'])
            ->all();
        $summary['notes'] = $order->notes;

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function groupSummary(WarehouseChecklist $checklist, ?User $actor = null): array
    {
        $checklist->loadMissing(['items', 'completer', 'deductor', 'stockLocation']);
        $location = $checklist->stockLocation;

        return [
            'id' => (int) $checklist->id,
            'location' => [
                'id' => $location !== null ? (int) $location->id : (int) $checklist->stock_location_id,
                'name' => $location?->name,
                'type' => $location?->type,
                'label' => $location?->label(),
            ],
            'status' => $checklist->status,
            'total_items' => $checklist->items->count(),
            'checked_items' => $checklist->items->where('is_checked', true)->count(),
            'completed_by' => $checklist->relationLoaded('completer') && $checklist->completer ? [
                'id' => (int) $checklist->completer->id,
                'name' => $checklist->completer->name,
                'username' => $checklist->completer->username,
            ] : ($checklist->completed_by !== null ? ['id' => (int) $checklist->completed_by] : null),
            'completed_at' => $checklist->completed_at?->toIso8601String(),
            // Stok lokasi ini sudah berkurang (tepat sekali) atau
            // belum; sebelum lengkap stok fisik belum berkurang.
            'stock_deducted' => $checklist->isStockDeducted(),
            'stock_deducted_at' => $checklist->stock_deducted_at?->toIso8601String(),
            'stock_deducted_by' => $checklist->relationLoaded('deductor') && $checklist->deductor ? [
                'id' => (int) $checklist->deductor->id,
                'name' => $checklist->deductor->name,
                'username' => $checklist->deductor->username,
            ] : ($checklist->stock_deducted_by !== null ? ['id' => (int) $checklist->stock_deducted_by] : null),
            // Aktor peminta boleh mencentang/menyelesaikan grup ini:
            // admin utama semua lokasi, admin_gudang hanya gudangnya.
            'can_mutate' => $actor !== null
                && $this->canMutateLocation($actor, (int) $checklist->stock_location_id),
        ];
    }

    private function targetChecklist(Order $order, User $actor, ?int $stockLocationId): ?WarehouseChecklist
    {
        $checklists = $this->ensureForOrder($order, $actor);

        if ($stockLocationId !== null) {
            if (! $this->canMutateLocation($actor, $stockLocationId)) {
                return null;
            }

            return $checklists->firstWhere('stock_location_id', $stockLocationId);
        }

        if ($actor->isAdministrator()) {
            // Tanpa lokasi eksplisit admin utama hanya bisa menarget
            // checklist tunggal; banyak lokasi wajib menyebut
            // stock_location_id agar tidak salah lokasi.
            return $checklists->count() === 1 ? $checklists->first() : null;
        }

        // Admin_gudang: checklist gudang luarnya sendiri.
        $visible = $this->visibleLocationIds($actor);
        if ($visible === null || count($visible) !== 1) {
            return null;
        }

        return $checklists->firstWhere('stock_location_id', $visible[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function targetNotFoundError(Order $order, User $actor, ?int $stockLocationId): array
    {
        if ($actor->isAdministrator() && $stockLocationId === null) {
            $count = $this->ensureForOrder($order, $actor)->count();
            if ($count > 1) {
                return $this->error(
                    'CHECKLIST_LOCATION_REQUIRED',
                    'Pesanan ini punya checklist di lebih dari satu lokasi. Sebutkan stock_location_id lokasi yang dimaksud.',
                    422,
                    ['checklist_locations' => $count],
                );
            }
        }

        return $this->error('NOT_FOUND', 'Checklist tidak ditemukan di lokasi gudang Anda.', 404);
    }

    /**
     * @param  array<string, mixed>  $deduction
     * @return array<string, mixed>
     */
    private function deductionSummary(array $deduction): array
    {
        return [
            'deducted_pieces' => (int) $deduction['deducted_pieces'],
            'already_deducted' => (bool) $deduction['already_deducted'],
            'movements' => $deduction['movements'],
        ];
    }

    /**
     * @param  array<string, mixed>  $deduction
     */
    private function auditStockDeducted(
        Order $order,
        WarehouseChecklist $checklist,
        User $actor,
        array $deduction,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        AuditLog::query()->create([
            'store_id' => $order->store_id,
            'actor_id' => $actor->id,
            'target_type' => 'warehouse_checklist',
            'entity_id' => $checklist->id,
            'action' => 'warehouse_checklist.stock_deducted',
            'changes' => [
                'order_id' => (int) $order->id,
                'order_number' => $order->order_number,
                'stock_location_id' => (int) $checklist->stock_location_id,
                'stock_deducted_pieces' => $deduction['deducted_pieces'],
            ],
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);
    }

    /**
     * Peringatan stok menipis/habis kini dipicu pengurangan checklist
     * (bukan finalisasi), hanya pada transisi melewati ambang.
     *
     * @param  array<string, mixed>  $deduction
     */
    private function notifyLowStock(Order $order, array $deduction): void
    {
        foreach ($deduction['stock_transitions'] ?? [] as $transition) {
            $product = $transition['product'];
            $before = (int) $transition['before'];
            $after = (int) $transition['after'];
            $threshold = AppNotificationService::LOW_STOCK_THRESHOLD;

            if ($before > 0 && $after <= 0) {
                $type = 'stock.empty';
                $title = 'Stok barang habis';
                $body = "Stok {$product->name} ({$product->item_code}) habis setelah checklist pesanan {$order->order_number} lengkap.";
            } elseif ($before > $threshold && $after <= $threshold) {
                $type = 'stock.low';
                $title = 'Stok barang menipis';
                $body = "Stok {$product->name} ({$product->item_code}) tersisa {$after} pcs "
                    ."setelah checklist pesanan {$order->order_number} lengkap.";
            } else {
                continue;
            }

            $this->notifications->notifyAdmins(
                storeId: (int) $order->store_id,
                exceptUserId: null,
                type: $type,
                title: $title,
                body: $body,
                targetType: 'product',
                targetId: (int) $product->id,
                targetPath: "/admin/barang/{$product->id}",
                dedupeKey: "stock:{$product->id}:{$type}:checklist:{$order->id}:{$after}",
            );
        }
    }

    /**
     * Broadcast ringkasan grup lokasi yang sama dengan payload API
     * admin utama setelah commit, agar tampilan admin utama dan
     * admin_gudang tersinkron realtime. Kegagalan transport tidak
     * menggagalkan transaksi.
     */
    private function broadcastChecklistChanged(
        Order $order,
        WarehouseChecklist $checklist,
        string $action,
        User $actor,
    ): void {
        $checklist->loadMissing(['items', 'completer', 'deductor', 'stockLocation']);
        $group = $this->groupSummary($checklist);
        // can_mutate bergantung penerima broadcast; jangan kirim
        // nilai menyesatkan, frontend menghitung dari role/lokasinya.
        unset($group['can_mutate']);
        $storeId = (int) $order->store_id;
        $orderId = (int) $order->id;
        $orderNumber = (string) $order->order_number;
        $actorId = (int) $actor->id;
        $serverTime = now()->toIso8601String();

        DB::afterCommit(static function () use ($storeId, $orderId, $orderNumber, $action, $group, $actorId, $serverTime): void {
            try {
                event(new WarehouseChecklistChanged(
                    storeId: $storeId,
                    orderId: $orderId,
                    orderNumber: $orderNumber,
                    action: $action,
                    checklistGroup: $group,
                    actorId: $actorId,
                    serverTime: $serverTime,
                ));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Kelompok alokasi pesanan per lokasi: qty pcs per barang di lokasi
     * itu saja. Tanpa alokasi (data manual lama) seluruh item dianggap
     * dari lokasi store.
     *
     * @return array<int, array{location: StockLocation, items: list<array<string, mixed>>}>
     */
    private function allocationGroups(Order $order): array
    {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                OrderItemStockAllocation::STATUS_RESERVED,
                OrderItemStockAllocation::STATUS_CONSUMED,
            ])
            ->with('stockLocation')
            ->orderBy('id')
            ->get();

        $orderItemsById = $order->items->keyBy('id');
        $groups = [];

        if ($allocations->isEmpty()) {
            $storeLocation = $this->stockLocations->ensureStoreLocation((int) $order->store_id);
            $items = [];
            foreach ($order->items as $orderItem) {
                $items[] = [
                    'order_item_id' => (int) $orderItem->id,
                    'product_id' => $orderItem->product_id !== null ? (int) $orderItem->product_id : null,
                    'item_code_snapshot' => $orderItem->item_code_snapshot,
                    'product_name_snapshot' => $orderItem->product_name_snapshot,
                    'input_quantity' => (int) $orderItem->input_quantity,
                    'input_unit' => $orderItem->input_unit,
                    'snapshot_pieces_per_box' => (int) $orderItem->snapshot_pieces_per_box,
                    'total_pieces' => (int) $orderItem->total_pieces,
                ];
            }
            if ($items !== []) {
                $groups[(int) $storeLocation->id] = [
                    'location' => $storeLocation,
                    'items' => $items,
                ];
            }

            return $groups;
        }

        foreach ($allocations as $allocation) {
            $location = $allocation->stockLocation;
            if ($location === null) {
                continue;
            }
            $locationId = (int) $location->id;
            $groups[$locationId] ??= ['location' => $location, 'items' => []];

            $key = $allocation->product_id !== null
                ? 'product:'.$allocation->product_id
                : 'code:'.$allocation->item_code_snapshot;

            if (! isset($groups[$locationId]['items'][$key])) {
                $orderItem = $allocation->order_item_id !== null
                    ? $orderItemsById->get($allocation->order_item_id)
                    : null;
                $groups[$locationId]['items'][$key] = [
                    'order_item_id' => $allocation->order_item_id !== null ? (int) $allocation->order_item_id : null,
                    'product_id' => $allocation->product_id !== null ? (int) $allocation->product_id : null,
                    'item_code_snapshot' => $allocation->item_code_snapshot,
                    'product_name_snapshot' => $allocation->product_name_snapshot,
                    'snapshot_pieces_per_box' => $orderItem !== null ? (int) $orderItem->snapshot_pieces_per_box : 1,
                    'order_input_quantity' => $orderItem !== null ? (int) $orderItem->input_quantity : null,
                    'order_input_unit' => $orderItem?->input_unit,
                    'order_total_pieces' => $orderItem !== null ? (int) $orderItem->total_pieces : null,
                    'total_pieces' => 0,
                ];
            }
            $groups[$locationId]['items'][$key]['total_pieces'] += (int) $allocation->quantity_pieces;
        }

        // Urutan lokasi: store dulu, lalu gudang luar urut dibuat.
        uasort($groups, function (array $a, array $b): int {
            $rankA = $a['location']->isStore() ? 0 : 1;
            $rankB = $b['location']->isStore() ? 0 : 1;

            return [$rankA, (int) $a['location']->id] <=> [$rankB, (int) $b['location']->id];
        });

        foreach ($groups as $locationId => $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                // Qty lokasi sama persis dengan baris pesanan: tampilkan
                // satuan asal (mis. 2 box). Split antar lokasi: qty
                // lokasi dalam pcs agar tidak menyesatkan.
                $isWholeLine = $item['order_total_pieces'] !== null
                    && (int) $item['total_pieces'] === (int) $item['order_total_pieces'];
                $items[] = [
                    'order_item_id' => $item['order_item_id'],
                    'product_id' => $item['product_id'],
                    'item_code_snapshot' => $item['item_code_snapshot'],
                    'product_name_snapshot' => $item['product_name_snapshot'],
                    'input_quantity' => $isWholeLine ? (int) $item['order_input_quantity'] : (int) $item['total_pieces'],
                    'input_unit' => $isWholeLine ? (string) $item['order_input_unit'] : 'pcs',
                    'snapshot_pieces_per_box' => (int) $item['snapshot_pieces_per_box'],
                    'total_pieces' => (int) $item['total_pieces'],
                ];
            }
            $groups[$locationId]['items'] = $items;
        }

        return $groups;
    }

    /**
     * @param  list<array<string, mixed>>  $desiredItems
     */
    private function syncItems(Order $order, WarehouseChecklist $checklist, array $desiredItems, ?User $actor): void
    {
        $existing = $checklist->items()->lockForUpdate()->get();
        $existingByKey = $existing->keyBy(
            fn (WarehouseChecklistItem $item): string => $item->product_id !== null
                ? 'product:'.$item->product_id
                : 'code:'.$item->item_code_snapshot
        );
        $seenKeys = [];
        $changed = false;

        foreach ($desiredItems as $desired) {
            $key = $desired['product_id'] !== null
                ? 'product:'.$desired['product_id']
                : 'code:'.$desired['item_code_snapshot'];
            $seenKeys[] = $key;
            /** @var WarehouseChecklistItem|null $item */
            $item = $existingByKey->get($key);

            if ($item === null) {
                WarehouseChecklistItem::query()->create([
                    'store_id' => $order->store_id,
                    'warehouse_checklist_id' => $checklist->id,
                    'order_item_id' => $desired['order_item_id'],
                    'product_id' => $desired['product_id'],
                    'item_code_snapshot' => $desired['item_code_snapshot'],
                    'product_name_snapshot' => $desired['product_name_snapshot'],
                    'input_quantity' => $desired['input_quantity'],
                    'input_unit' => $desired['input_unit'],
                    'snapshot_pieces_per_box' => $desired['snapshot_pieces_per_box'],
                    'total_pieces' => $desired['total_pieces'],
                    'is_checked' => false,
                ]);
                $changed = true;

                continue;
            }

            $snapshotChanged = (int) $item->input_quantity !== (int) $desired['input_quantity']
                || $item->input_unit !== $desired['input_unit']
                || (int) $item->snapshot_pieces_per_box !== (int) $desired['snapshot_pieces_per_box']
                || (int) $item->total_pieces !== (int) $desired['total_pieces']
                || $item->item_code_snapshot !== $desired['item_code_snapshot']
                || $item->product_name_snapshot !== $desired['product_name_snapshot'];

            if ($snapshotChanged) {
                $item->fill([
                    'order_item_id' => $desired['order_item_id'],
                    'item_code_snapshot' => $desired['item_code_snapshot'],
                    'product_name_snapshot' => $desired['product_name_snapshot'],
                    'input_quantity' => $desired['input_quantity'],
                    'input_unit' => $desired['input_unit'],
                    'snapshot_pieces_per_box' => $desired['snapshot_pieces_per_box'],
                    'total_pieces' => $desired['total_pieces'],
                    'is_checked' => false,
                    'checked_by' => null,
                    'checked_at' => null,
                ])->save();
                $changed = true;
            } elseif ((int) ($item->order_item_id ?? 0) !== (int) ($desired['order_item_id'] ?? 0)) {
                $item->order_item_id = $desired['order_item_id'];
                $item->save();
            }
        }

        foreach ($existingByKey as $key => $item) {
            if (! in_array($key, $seenKeys, true)) {
                $item->delete();
                $changed = true;
            }
        }

        if ($changed && $checklist->stock_deducted_at !== null) {
            // Isi checklist berubah (revisi alokasi): alokasi baru
            // belum terkurangi, penanda pengurangan direset agar
            // complete() berikutnya mengurangi alokasi baru tepat
            // sekali. Bagian lama yang terkurangi sudah di-restock
            // saat revisi melepas alokasi lama.
            $checklist->stock_deducted_at = null;
            $checklist->stock_deducted_by = null;
            $checklist->save();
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
                    'stock_location_id' => (int) $checklist->stock_location_id,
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
        return $checklist->load(['items.checker', 'completer', 'deductor', 'stockLocation']);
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

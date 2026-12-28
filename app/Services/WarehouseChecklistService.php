<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItemStockAllocation;
use App\Models\StockLocation;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Models\WarehouseChecklistItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Checklist pengambilan barang per lokasi ambil.
 *
 * Satu pesanan confirmed/finalized bisa punya beberapa checklist:
 * satu untuk lokasi store (role warehouse) dan satu untuk tiap gudang
 * luar yang kebagian alokasi (admin_gudang gudang itu). Item checklist
 * hanya berisi qty alokasi di lokasi tersebut, dengan keterangan
 * lokasi "Stock Gudang Store" / "Stock Gudang Luar {nama}". Admin
 * utama memantau semua lokasi; mutasi centang/selesai/buka lagi hanya
 * gudang lokasi terkait.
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
     * Lokasi yang boleh dilihat aktor: admin semua lokasi store-nya,
     * warehouse lokasi store, admin_gudang gudang luarnya. Akun
     * multi-akses warehouse+admin_gudang melihat (dan boleh
     * memutasi) kedua lokasi itu; akses sales saja tidak memberi
     * lokasi checklist.
     *
     * @return list<int>|null null = semua lokasi
     */
    public function visibleLocationIds(User $actor): ?array
    {
        if ($actor->isAdministrator()) {
            return null;
        }

        $locationIds = [];
        if ($actor->isWarehouse()) {
            $locationIds[] = (int) $this->stockLocations->ensureStoreLocation((int) $actor->store_id)->id;
        }
        if ($actor->isAdminGudang() && $actor->stock_location_id !== null) {
            $locationIds[] = (int) $actor->stock_location_id;
        }

        return array_values(array_unique($locationIds));
    }

    public function canMutateLocation(User $actor, int $locationId): bool
    {
        $visible = $this->visibleLocationIds($actor);

        return $visible !== null && in_array($locationId, $visible, true)
            && ($actor->isWarehouse() || $actor->isAdminGudang());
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

            return [
                'checklists' => $this->ensureForOrder($order, $actor),
                'order' => $order,
                'idempotent_replay' => false,
            ];
        }, 3);
    }

    /**
     * Tandai checklist lokasi aktor selesai. Semua item lokasi itu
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
                return $this->error('NOT_FOUND', 'Checklist tidak ditemukan di lokasi gudang Anda.', 404);
            }

            if ($checklist->isCompleted()) {
                return [
                    'checklists' => $this->ensureForOrder($order, $actor),
                    'order' => $order,
                    'idempotent_replay' => true,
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
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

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
            ];
        }, 3);
    }

    /**
     * Buka lagi checklist lokasi aktor yang sudah selesai.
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
                return $this->error('NOT_FOUND', 'Checklist tidak ditemukan di lokasi gudang Anda.', 404);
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
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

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
    public function summaryArray(Order $order, Collection $checklists): array
    {
        $groups = $checklists->map(fn (WarehouseChecklist $c): array => $this->groupSummary($c))->all();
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
    public function detailArray(Order $order, Collection $checklists): array
    {
        $order->loadMissing(['owner', 'sale:id,order_id,sale_number']);

        $summary = $this->summaryArray($order, $checklists);
        $summary['groups'] = $checklists->map(function (WarehouseChecklist $checklist): array {
            $checklist->loadMissing(['items.checker', 'completer', 'stockLocation']);
            $location = $checklist->stockLocation;

            return [
                'location' => [
                    'id' => $location !== null ? (int) $location->id : (int) $checklist->stock_location_id,
                    'name' => $location?->name,
                    'type' => $location?->type,
                    'label' => $location?->label(),
                ],
                'checklist' => $this->groupSummary($checklist),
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
    private function groupSummary(WarehouseChecklist $checklist): array
    {
        $checklist->loadMissing(['items', 'completer', 'stockLocation']);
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

        // Tanpa lokasi eksplisit: checklist lokasi aktor sendiri
        // (warehouse = store, admin_gudang = gudang luarnya).
        $visible = $this->visibleLocationIds($actor);
        if ($visible === null || count($visible) !== 1) {
            return null;
        }

        return $checklists->firstWhere('stock_location_id', $visible[0]);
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
        return $checklist->load(['items.checker', 'completer', 'stockLocation']);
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

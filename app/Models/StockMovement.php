<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log riwayat pergerakan stok. Setiap pergerakan (transfer,
 * pengurangan checklist, edit qty, tambah/hapus stok, cancel/release
 * reservasi, retur) mencatat siapa (actor), kapan (created_at),
 * dari/ke lokasi, qty fisik lokasi sebelum/sesudah
 * (location_balance_*), saldo reservasi lokasi sebelum/sesudah
 * (reserved_*), dan referensi order/checklist/transfer/operasi.
 * `balance_before/after` adalah saldo agregat produk (kompatibilitas
 * lama); saldo per lokasi ada di location_balance_*.
 */
class StockMovement extends Model
{
    use BelongsToStore;

    /** Tipe event gabungan pasangan transfer_out/transfer_in di API riwayat. */
    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_CHECKLIST_DEDUCTION = 'checklist_deduction';

    public const TYPE_TRANSFER_OUT = 'transfer_out';

    public const TYPE_TRANSFER_IN = 'transfer_in';

    public const TYPE_RESERVATION_RELEASED = 'reservation_released';

    public const TYPE_CANCEL_RESTOCK = 'cancel_restock';

    public const TYPE_REVISION_RESTOCK = 'revision_restock';

    public const TYPE_RETURN_OFFSET = 'return_offset';

    /** Permintaan pindah stok gudang luar ditolak admin utama (delta 0, stok tidak bergerak). */
    public const TYPE_WAREHOUSE_TRANSFER_REJECTED = 'warehouse_transfer_rejected';

    /** @var list<string> */
    public const ALL_TYPES = [
        'initial_stock',
        'restock',
        'sale',
        self::TYPE_CHECKLIST_DEDUCTION,
        self::TYPE_TRANSFER_OUT,
        self::TYPE_TRANSFER_IN,
        self::TYPE_RESERVATION_RELEASED,
        self::TYPE_CANCEL_RESTOCK,
        self::TYPE_REVISION_RESTOCK,
        self::TYPE_RETURN_OFFSET,
        'return_received',
        'return_inspection_out',
        'return_inspection_sellable',
        'return_inspection_unsellable',
        'external_warehouse_adjustment',
        'external_warehouse_stock_removed',
        self::TYPE_WAREHOUSE_TRANSFER_REJECTED,
    ];

    /**
     * Label manusiawi Bahasa Indonesia per tipe pergerakan untuk API
     * riwayat. Frontend menampilkan `label` apa adanya; nilai mentah
     * snake_case hanya ada di `type`/`movement_type` sebagai kode.
     *
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        self::TYPE_TRANSFER => 'Transfer stok',
        self::TYPE_TRANSFER_OUT => 'Transfer stok',
        self::TYPE_TRANSFER_IN => 'Transfer stok',
        'initial_stock' => 'Stok awal',
        'restock' => 'Penerimaan stok',
        'sale' => 'Penjualan',
        self::TYPE_CHECKLIST_DEDUCTION => 'Checklist pesanan',
        self::TYPE_RESERVATION_RELEASED => 'Reservasi dilepas',
        self::TYPE_CANCEL_RESTOCK => 'Stok kembali dari pesanan batal',
        self::TYPE_REVISION_RESTOCK => 'Stok kembali dari revisi pesanan',
        self::TYPE_RETURN_OFFSET => 'Retur layak jual (offset reservasi)',
        'return_received' => 'Retur diterima',
        'return_inspection_out' => 'Pemeriksaan retur selesai',
        'return_inspection_sellable' => 'Retur layak jual',
        'return_inspection_unsellable' => 'Retur tidak layak jual',
        'external_warehouse_adjustment' => 'Penyesuaian stok gudang luar',
        'external_warehouse_stock_removed' => 'Barang dihapus dari gudang luar',
        'external_warehouse_emptied' => 'Stok gudang luar dikosongkan',
        'external_warehouse_correction' => 'Koreksi stok gudang luar',
        'supplier_warehouse_receipt' => 'Penerimaan gudang luar dari Store',
        self::TYPE_WAREHOUSE_TRANSFER_REJECTED => 'Permintaan transfer ditolak',
        'mark_unsellable' => 'Ditandai tidak layak jual',
        'receive_unsellable' => 'Penerimaan stok tidak layak jual',
        'restore_sellable' => 'Dikembalikan layak jual',
        'write_off_unsellable' => 'Penghapusan stok tidak layak jual',
        'stock_adjustment' => 'Koreksi stok',
    ];

    /** @var array<string, string> */
    public const BUCKET_LABELS = [
        self::BUCKET_SELLABLE => 'Layak jual',
        self::BUCKET_UNSELLABLE => 'Tidak layak jual',
        self::BUCKET_RETURN_PENDING_INSPECTION => 'Menunggu pemeriksaan retur',
    ];

    public const BUCKET_SELLABLE = 'sellable';

    public const BUCKET_UNSELLABLE = 'unsellable';

    public const BUCKET_RETURN_PENDING_INSPECTION = 'return_pending_inspection';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'product_id',
        'stock_location_id',
        'from_stock_location_id',
        'to_stock_location_id',
        'location_balance_before',
        'location_balance_after',
        'reserved_before',
        'reserved_after',
        'item_code_snapshot',
        'product_name_snapshot',
        'stock_bucket',
        'movement_type',
        'quantity_delta',
        'balance_before',
        'balance_after',
        'reference_type',
        'reference_id',
        'pair_group_id',
        'actor_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
            'reference_id' => 'integer',
            'stock_location_id' => 'integer',
            'from_stock_location_id' => 'integer',
            'to_stock_location_id' => 'integer',
            'location_balance_before' => 'integer',
            'location_balance_after' => 'integer',
            'reserved_before' => 'integer',
            'reserved_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function fromStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'from_stock_location_id');
    }

    public function toStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'to_stock_location_id');
    }

    public static function labelForType(?string $type): string
    {
        if ($type === null || $type === '') {
            return 'Pergerakan stok';
        }

        // Tipe tak dikenal tetap manusiawi, tidak pernah snake_case mentah.
        return self::TYPE_LABELS[$type]
            ?? ucfirst(str_replace('_', ' ', $type));
    }

    public static function labelForBucket(?string $bucket): string
    {
        return self::BUCKET_LABELS[$bucket ?? self::BUCKET_SELLABLE]
            ?? ucfirst(str_replace('_', ' ', (string) $bucket));
    }

    public function isTransfer(): bool
    {
        return in_array($this->movement_type, [self::TYPE_TRANSFER_OUT, self::TYPE_TRANSFER_IN], true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationArray(string $relation, ?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $location = $this->relationLoaded($relation) ? $this->{$relation} : null;

        return $location !== null
            ? $location->toApiArray()
            : ['id' => (int) $id];
    }

    /**
     * Bentuk ringkas lokasi untuk from_location/to_location/location:
     * {id, type: store|external, name, label}.
     *
     * @return array{id: int, type: ?string, name: ?string, label: ?string}|null
     */
    private function compactLocation(?StockLocation $location, ?int $id): ?array
    {
        if ($id === null) {
            return null;
        }

        return [
            'id' => (int) $id,
            'type' => $location?->type,
            'name' => $location?->name,
            'label' => $location?->label(),
        ];
    }

    private function loadedLocation(string $relation): ?StockLocation
    {
        return $this->relationLoaded($relation) ? $this->{$relation} : null;
    }

    /**
     * Payload satu event riwayat pergerakan untuk API.
     *
     * Pasangan transfer_out/transfer_in digabung menjadi SATU event
     * type=transfer (baris transfer_out sebagai basis, $counterpart
     * baris transfer_in-nya; bila hanya satu sisi yang ada, sisi lain
     * saldo/lokasinya null sebatas data yang tercatat). Event lain
     * satu baris = satu event.
     *
     * Field lama dipertahankan (movement_type, quantity_delta,
     * balance_before/after, location_balance_before/after,
     * stock_location/from_stock_location/to_stock_location,
     * reference_type/id, actor, notes, created_at); field baru:
     * event_id, movement_ids, type, label, quantity, direction,
     * quantity_delta_for_location, transfer_direction
     * (store_to_warehouse/warehouse_to_store, null bukan transfer),
     * narrative (kalimat manusia siap tampil untuk event transfer:
     * siapa memindahkan berapa dari mana ke mana, sisa tiap lokasi,
     * tanggal + jam WIB; null bukan transfer),
     * from_location/to_location/location,
     * from_balance_before/after, to_balance_before/after,
     * total_before/after, stock_bucket_label, reference{...},
     * transfer_id/order_id/checklist_id/dll, occurred_at.
     *
     * $filteredLocationId = lokasi filter aktif (atau gudang
     * admin_gudang): direction/quantity_delta/stock_location_id/
     * location_balance_* dibaca dari sisi lokasi itu. Tanpa filter,
     * quantity_delta transfer = 0 karena total stok tidak berubah.
     *
     * @param  array<string, mixed>|null  $reference  referensi terperkaya
     *                                                (nomor dokumen dll) dari StockMovementHistoryService
     * @return array<string, mixed>
     */
    public function toEventArray(
        ?StockMovement $counterpart = null,
        ?int $filteredLocationId = null,
        ?array $reference = null,
        ?array $transferRequest = null,
    ): array {
        $isTransfer = $this->isTransfer();
        $out = $isTransfer && $this->movement_type === self::TYPE_TRANSFER_IN ? $counterpart : $this;
        $in = $isTransfer && $this->movement_type === self::TYPE_TRANSFER_IN ? $this : $counterpart;
        if (! $isTransfer) {
            $out = null;
            $in = null;
        }

        $type = $isTransfer ? self::TYPE_TRANSFER : (string) $this->movement_type;
        $delta = (int) $this->quantity_delta;
        $isTransferRejected = $this->movement_type === self::TYPE_WAREHOUSE_TRANSFER_REJECTED;
        $quantity = $isTransfer
            ? abs((int) ($out?->quantity_delta ?? $in?->quantity_delta ?? $delta))
            : ($isTransferRejected && $transferRequest !== null
                ? (int) ($transferRequest['quantity_pieces'] ?? 0)
                : abs($delta));

        $fromId = $this->from_stock_location_id !== null ? (int) $this->from_stock_location_id : null;
        $toId = $this->to_stock_location_id !== null ? (int) $this->to_stock_location_id : null;
        $locationId = $this->stock_location_id !== null ? (int) $this->stock_location_id : null;
        $fromLocation = $this->loadedLocation('fromStockLocation');
        $toLocation = $this->loadedLocation('toStockLocation');
        $location = $this->loadedLocation('stockLocation');

        if (! $isTransfer) {
            // Lokasi dari/ke hanya bila relevan: asal = tujuan yang
            // sama (reservasi dilepas, koreksi bucket) cukup `location`.
            if ($fromId !== null && $fromId === $toId) {
                $fromId = null;
                $toId = null;
                $fromLocation = null;
                $toLocation = null;
            }
            if ($fromId === null && $toId === null && $locationId !== null) {
                if ($delta < 0) {
                    $fromId = $locationId;
                    $fromLocation = $location;
                } elseif ($delta > 0) {
                    $toId = $locationId;
                    $toLocation = $location;
                }
            }
        }

        // Sisi lokasi yang dibaca field lama (stock_location_id,
        // location_balance_*, reserved_*): sisi filter bila cocok,
        // selain itu baris basis (transfer: sisi asal).
        $side = $this;
        $direction = null;
        $quantityDelta = $delta;
        $quantityDeltaForLocation = $filteredLocationId !== null ? $delta : null;
        if ($isTransfer) {
            if ($filteredLocationId !== null && $filteredLocationId === $fromId) {
                $side = $out ?? $this;
                $direction = 'out';
                $quantityDelta = -$quantity;
            } elseif ($filteredLocationId !== null && $filteredLocationId === $toId) {
                $side = $in ?? $this;
                $direction = 'in';
                $quantityDelta = $quantity;
            } else {
                $side = $out ?? $this;
                $quantityDelta = 0;
                $quantityDeltaForLocation = null;
            }
            if ($direction !== null) {
                $quantityDeltaForLocation = $quantityDelta;
            }
        } else {
            $direction = $delta > 0 ? 'in' : ($delta < 0 ? 'out' : 'none');
        }

        $fromBalanceBefore = $isTransfer
            ? $out?->location_balance_before
            : ($isTransferRejected ? $this->location_balance_before
                : ($fromId !== null && $delta < 0 ? $this->location_balance_before : null));
        $fromBalanceAfter = $isTransfer
            ? $out?->location_balance_after
            : ($isTransferRejected ? $this->location_balance_after
                : ($fromId !== null && $delta < 0 ? $this->location_balance_after : null));
        $toBalanceBefore = $isTransfer
            ? $in?->location_balance_before
            : ($isTransferRejected ? ($transferRequest['to_balance'] ?? null)
                : ($toId !== null && $delta > 0 ? $this->location_balance_before : null));
        $toBalanceAfter = $isTransfer
            ? $in?->location_balance_after
            : ($isTransferRejected ? ($transferRequest['to_balance'] ?? null)
                : ($toId !== null && $delta > 0 ? $this->location_balance_after : null));

        $referenceType = $this->reference_type !== null && $this->reference_type !== ''
            ? (string) $this->reference_type
            : null;
        $referenceId = $this->reference_id !== null ? (int) $this->reference_id : null;
        $reference ??= $referenceType !== null && $referenceId !== null && $referenceId > 0
            ? [
                'type' => $referenceType,
                'id' => $referenceId,
                'label' => self::labelForReferenceType($referenceType).' #'.$referenceId,
                'number' => null,
                'order_id' => $referenceType === 'order' ? $referenceId : null,
                'order_number' => null,
            ]
            : null;

        $product = $this->relationLoaded('product') ? $this->product : null;
        $actor = $this->relationLoaded('actor') ? $this->actor : null;
        $occurredAt = ($out ?? $this)->created_at?->toIso8601String();

        $transferDirection = null;
        if ($isTransferRejected) {
            $transferDirection = StockTransfer::DIRECTION_WAREHOUSE_TO_STORE;
        }
        if ($isTransfer && $fromLocation !== null && $toLocation !== null) {
            $transferDirection = $fromLocation->isStore() && $toLocation->isExternal()
                ? StockTransfer::DIRECTION_STORE_TO_WAREHOUSE
                : ($fromLocation->isExternal() && $toLocation->isStore()
                    ? StockTransfer::DIRECTION_WAREHOUSE_TO_STORE
                    : null);
        }
        $narrative = null;
        if ($isTransfer && $transferRequest !== null) {
            // Transfer hasil persetujuan permintaan admin_gudang:
            // narasi menyebut pengaju dan penyetuju.
            $narrative = $this->transferRequestNarrative(
                approved: true,
                transferRequest: $transferRequest,
                quantity: $quantity,
                productName: $product?->name ?? $this->product_name_snapshot,
                itemCode: $product?->item_code ?? $this->item_code_snapshot,
                fromLocation: $fromLocation,
                toLocation: $toLocation,
                fromBalanceAfter: $fromBalanceAfter !== null ? (int) $fromBalanceAfter : null,
                toBalanceAfter: $toBalanceAfter !== null ? (int) $toBalanceAfter : null,
                occurredAt: ($out ?? $this)->created_at,
            );
        } elseif ($isTransfer) {
            $narrative = $this->transferNarrative(
                actorName: $actor?->name ?? $actor?->username,
                quantity: $quantity,
                productName: $product?->name ?? $this->product_name_snapshot,
                itemCode: $product?->item_code ?? $this->item_code_snapshot,
                fromLocation: $fromLocation,
                toLocation: $toLocation,
                fromBalanceAfter: $fromBalanceAfter !== null ? (int) $fromBalanceAfter : null,
                toBalanceAfter: $toBalanceAfter !== null ? (int) $toBalanceAfter : null,
                occurredAt: ($out ?? $this)->created_at,
            );
        } elseif ($isTransferRejected && $transferRequest !== null) {
            $narrative = $this->transferRequestNarrative(
                approved: false,
                transferRequest: $transferRequest,
                quantity: $quantity,
                productName: $product?->name ?? $this->product_name_snapshot,
                itemCode: $product?->item_code ?? $this->item_code_snapshot,
                fromLocation: $fromLocation,
                toLocation: $toLocation,
                fromBalanceAfter: $fromBalanceAfter !== null ? (int) $fromBalanceAfter : null,
                toBalanceAfter: $toBalanceAfter !== null ? (int) $toBalanceAfter : null,
                occurredAt: $this->created_at,
            );
        }

        return [
            'id' => (int) ($out ?? $this)->id,
            'event_id' => $isTransfer && in_array($referenceType, ['stock_transfer', 'stock_transfer_order'], true) && $referenceId
                ? 'transfer:'.$referenceId
                : 'movement:'.(int) ($out ?? $this)->id,
            'movement_ids' => array_values(array_filter([
                $out !== null ? (int) $out->id : null,
                $in !== null ? (int) $in->id : null,
                ! $isTransfer ? (int) $this->id : null,
            ])),
            'type' => $type,
            'movement_type' => $type,
            'legacy_movement_types' => $isTransfer
                ? array_values(array_filter([
                    $out !== null ? self::TYPE_TRANSFER_OUT : null,
                    $in !== null ? self::TYPE_TRANSFER_IN : null,
                ]))
                : [$type],
            'label' => self::labelForType($type),
            'quantity' => $quantity,
            'quantity_delta' => $quantityDelta,
            'quantity_delta_for_location' => $quantityDeltaForLocation,
            'direction' => $direction,
            'transfer_direction' => $transferDirection,
            'narrative' => $narrative,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'product' => [
                'id' => $this->product_id !== null ? (int) $this->product_id : null,
                'item_code' => $product?->item_code ?? $this->item_code_snapshot,
                'name' => $product?->name ?? $this->product_name_snapshot,
            ],
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'stock_bucket' => $this->stock_bucket ?? self::BUCKET_SELLABLE,
            'stock_bucket_label' => self::labelForBucket($this->stock_bucket),
            'location' => $this->compactLocation($side->loadedLocation('stockLocation') ?? $location, $side->stock_location_id !== null ? (int) $side->stock_location_id : $locationId),
            'from_location' => $this->compactLocation($fromLocation, $fromId),
            'to_location' => $this->compactLocation($toLocation, $toId),
            'stock_location_id' => $side->stock_location_id !== null ? (int) $side->stock_location_id : null,
            'stock_location' => $side->locationArray('stockLocation', $side->stock_location_id !== null ? (int) $side->stock_location_id : null),
            'from_stock_location_id' => $this->from_stock_location_id !== null ? (int) $this->from_stock_location_id : null,
            'from_stock_location' => $this->locationArray('fromStockLocation', $this->from_stock_location_id !== null ? (int) $this->from_stock_location_id : null),
            'to_stock_location_id' => $this->to_stock_location_id !== null ? (int) $this->to_stock_location_id : null,
            'to_stock_location' => $this->locationArray('toStockLocation', $this->to_stock_location_id !== null ? (int) $this->to_stock_location_id : null),
            'location_balance_before' => $side->location_balance_before !== null ? (int) $side->location_balance_before : null,
            'location_balance_after' => $side->location_balance_after !== null ? (int) $side->location_balance_after : null,
            'from_balance_before' => $fromBalanceBefore !== null ? (int) $fromBalanceBefore : null,
            'from_balance_after' => $fromBalanceAfter !== null ? (int) $fromBalanceAfter : null,
            'to_balance_before' => $toBalanceBefore !== null ? (int) $toBalanceBefore : null,
            'to_balance_after' => $toBalanceAfter !== null ? (int) $toBalanceAfter : null,
            'reserved_before' => $side->reserved_before !== null ? (int) $side->reserved_before : null,
            'reserved_after' => $side->reserved_after !== null ? (int) $side->reserved_after : null,
            'balance_before' => (int) $this->balance_before,
            'balance_after' => (int) $this->balance_after,
            'total_before' => (int) $this->balance_before,
            'total_after' => (int) $this->balance_after,
            'reference' => $reference,
            'reference_type' => $referenceType,
            'reference_id' => (int) $this->reference_id,
            'transfer_id' => in_array($referenceType, ['stock_transfer', 'stock_transfer_order'], true) ? $referenceId : null,
            'warehouse_transfer_request_id' => $transferRequest !== null
                ? (int) $transferRequest['id']
                : ($referenceType === 'warehouse_transfer_request' ? $referenceId : null),
            'requested_by' => $transferRequest['requested_by'] ?? null,
            'reviewed_by' => $transferRequest['reviewed_by'] ?? null,
            'order_id' => $reference['order_id'] ?? ($referenceType === 'order' ? $referenceId : null),
            'checklist_id' => $referenceType === 'warehouse_checklist' ? $referenceId : null,
            'sales_return_id' => $referenceType === 'sales_return' ? $referenceId : null,
            'sales_return_inspection_id' => $referenceType === 'sales_return_inspection' ? $referenceId : null,
            'stock_receipt_id' => $referenceType === 'stock_receipt' ? $referenceId : null,
            'stock_operation_id' => $referenceType === 'stock_operation' ? $referenceId : null,
            'pair_group_id' => $this->pair_group_id,
            'actor' => [
                'id' => $actor !== null ? (int) $actor->id : ($this->actor_id !== null ? (int) $this->actor_id : null),
                'name' => $actor?->name,
                'username' => $actor?->username,
            ],
            'notes' => ($out ?? $this)->notes,
            'occurred_at' => $occurredAt,
            'created_at' => $occurredAt,
        ];
    }

    /**
     * Kalimat riwayat transfer siap tampil, dua arah sama bentuknya:
     * "{aktor} memindahkan {qty} pcs {barang} ({kode}) dari {asal}
     * ke {tujuan}. Sisa {asal}: {x} pcs; sisa {tujuan}: {y} pcs.
     * {tanggal} pukul {jam} WIB."
     * Tanggal/jam selalu Asia/Jakarta (WIB) walau created_at UTC.
     */
    private function transferNarrative(
        ?string $actorName,
        int $quantity,
        ?string $productName,
        ?string $itemCode,
        ?StockLocation $fromLocation,
        ?StockLocation $toLocation,
        ?int $fromBalanceAfter,
        ?int $toBalanceAfter,
        ?CarbonInterface $occurredAt = null,
    ): string {
        $actorLabel = $actorName !== null && trim($actorName) !== '' ? trim($actorName) : 'Pengguna';
        $productLabel = $productName !== null && trim($productName) !== '' ? trim($productName) : 'barang';
        if ($itemCode !== null && trim($itemCode) !== '') {
            $productLabel .= ' ('.trim($itemCode).')';
        }
        $fromLabel = $fromLocation?->label() ?? 'lokasi asal';
        $toLabel = $toLocation?->label() ?? 'lokasi tujuan';

        $sentence = "{$actorLabel} memindahkan {$quantity} pcs {$productLabel} "
            ."dari {$fromLabel} ke {$toLabel}.";
        if ($fromBalanceAfter !== null && $toBalanceAfter !== null) {
            $sentence .= " Sisa {$fromLabel}: {$fromBalanceAfter} pcs; "
                ."sisa {$toLabel}: {$toBalanceAfter} pcs.";
        }
        if ($occurredAt !== null) {
            $jakarta = $occurredAt->copy()->setTimezone('Asia/Jakarta');
            $sentence .= ' '.$jakarta->translatedFormat('j F Y')
                .' pukul '.$jakarta->format('H.i').' WIB.';
        }

        return $sentence;
    }

    /**
     * Kalimat riwayat permintaan pindah stok gudang luar:
     * disetujui = siapa mengajukan, siapa menyetujui, berapa, dari
     * mana ke mana, sisa tiap lokasi, tanggal + jam WIB; ditolak =
     * siapa mengajukan, siapa menolak, stok tidak bergerak, sisa
     * tiap lokasi, alasan penolakan bila ada, tanggal + jam WIB.
     *
     * @param  array<string, mixed>  $transferRequest
     */
    private function transferRequestNarrative(
        bool $approved,
        array $transferRequest,
        int $quantity,
        ?string $productName,
        ?string $itemCode,
        ?StockLocation $fromLocation,
        ?StockLocation $toLocation,
        ?int $fromBalanceAfter,
        ?int $toBalanceAfter,
        ?CarbonInterface $occurredAt = null,
    ): string {
        $requesterLabel = trim((string) ($transferRequest['requested_by']['name'] ?? ''))
            ?: 'Admin gudang';
        $reviewerLabel = trim((string) ($transferRequest['reviewed_by']['name'] ?? ''))
            ?: 'Admin utama';
        $productLabel = $productName !== null && trim($productName) !== '' ? trim($productName) : 'barang';
        if ($itemCode !== null && trim($itemCode) !== '') {
            $productLabel .= ' ('.trim($itemCode).')';
        }
        $fromLabel = $fromLocation?->label() ?? 'lokasi asal';
        $toLabel = $toLocation?->label() ?? 'lokasi tujuan';

        $sentence = "{$requesterLabel} mengajukan pindah {$quantity} pcs {$productLabel} "
            ."dari {$fromLabel} ke {$toLabel}; ";
        $sentence .= $approved
            ? "{$reviewerLabel} menyetujui dan memindahkannya."
            : "{$reviewerLabel} menolak permintaan itu sehingga stok tidak bergerak.";
        if ($fromBalanceAfter !== null && $toBalanceAfter !== null) {
            $sentence .= " Sisa {$fromLabel}: {$fromBalanceAfter} pcs; "
                ."sisa {$toLabel}: {$toBalanceAfter} pcs.";
        } elseif ($fromBalanceAfter !== null) {
            $sentence .= " Sisa {$fromLabel}: {$fromBalanceAfter} pcs.";
        }
        $reviewReason = trim((string) ($transferRequest['review_reason'] ?? ''));
        if (! $approved && $reviewReason !== '') {
            $sentence .= " Alasan penolakan: {$reviewReason}.";
        }
        if ($occurredAt !== null) {
            $jakarta = $occurredAt->copy()->setTimezone('Asia/Jakarta');
            $sentence .= ' '.$jakarta->translatedFormat('j F Y')
                .' pukul '.$jakarta->format('H.i').' WIB.';
        }

        return $sentence;
    }

    public static function labelForReferenceType(string $referenceType): string
    {
        return match ($referenceType) {
            'stock_transfer' => 'Transfer stok',
            'stock_transfer_order' => 'Transfer stok',
            'order' => 'Pesanan',
            'warehouse_checklist' => 'Checklist pesanan',
            'sales_return' => 'Retur penjualan',
            'sales_return_inspection' => 'Pemeriksaan retur',
            'stock_receipt' => 'Penerimaan stok',
            'stock_operation' => 'Operasi stok',
            'stock_location' => 'Lokasi stok',
            'warehouse_transfer_request' => 'Permintaan pindah stok gudang luar',
            default => ucfirst(str_replace('_', ' ', $referenceType)),
        };
    }

    /**
     * Kompatibilitas pemanggil lama (detail operasi stok): satu baris
     * movement sebagai satu event.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return $this->toEventArray();
    }
}

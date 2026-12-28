<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Checklist lokasi berubah (centang/selesai/buka lagi/pengurangan
 * stok). Payload sama bentuknya dengan ringkasan checklist per lokasi
 * pada payload API admin utama (group summary), tanpa harga/customer,
 * agar tampilan admin utama dan admin_gudang tersinkron realtime:
 * penerima cukup mengganti grup lokasi itu atau memuat ulang detail.
 */
class WarehouseChecklistChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $checklistGroup  ringkasan grup lokasi (sama seperti API)
     */
    public function __construct(
        public readonly int $storeId,
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly string $action,
        public readonly array $checklistGroup,
        public readonly ?int $actorId,
        public readonly string $serverTime,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('store.'.$this->storeId.'.checklists.updates'),
            new PrivateChannel('store.'.$this->storeId.'.checklists.order.'.$this->orderId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'warehouse_checklist.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'order_number' => $this->orderNumber,
            'action' => $this->action,
            'checklist' => $this->checklistGroup,
            'actor_id' => $this->actorId,
            'server_time' => $this->serverTime,
        ];
    }
}

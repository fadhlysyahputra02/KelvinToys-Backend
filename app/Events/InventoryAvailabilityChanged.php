<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InventoryAvailabilityChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly int $storeId,
        public readonly int $productId,
        public readonly int $inventoryRevision,
        public readonly string $reason,
        public readonly string $serverTime,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('store.'.$this->storeId.'.inventory.updates'),
            new PrivateChannel('store.'.$this->storeId.'.inventory.product.'.$this->productId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'inventory.availability_changed';
    }

    /**
     * Public-safe invalidation payload only. Never includes customer, order details, cost, or secrets.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'product_id' => $this->productId,
            'inventory_revision' => $this->inventoryRevision,
            'reason' => $this->reason,
            'server_time' => $this->serverTime,
        ];
    }
}

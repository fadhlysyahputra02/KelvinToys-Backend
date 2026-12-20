<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Notifikasi baru untuk satu pengguna, disiarkan ke channel privatnya.
 *
 * ShouldBroadcastNow (turunan ShouldBroadcast) mengikuti pola
 * InventoryAvailabilityChanged: pengiriman tidak bergantung queue
 * worker, dan kegagalan transport tidak menggagalkan transaksi yang
 * sudah commit — daftar notifikasi tetap bisa diambil lewat API.
 */
class NotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $notification  item notifikasi (kontrak API)
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $notification,
        public readonly int $unreadCount,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('user.'.$this->userId.'.notifications'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * Payload sama seperti item API ditambah unread_count terbaru.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            ...$this->notification,
            'unread_count' => $this->unreadCount,
        ];
    }
}

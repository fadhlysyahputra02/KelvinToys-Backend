<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(
        private readonly AppNotificationService $notifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'unread_only' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 20);

        $paginator = AppNotification::query()
            ->where('user_id', $user->id)
            ->when(
                (bool) ($validated['unread_only'] ?? false),
                fn ($query) => $query->whereNull('read_at'),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())
                ->map(fn (AppNotification $notification): array => $notification->toApiArray())
                ->all(),
            'unread_count' => $this->notifications->unreadCountFor((int) $user->id),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success([
            'unread_count' => $this->notifications->unreadCountFor((int) $user->id),
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Hanya milik sendiri (scope toko model ikut membatasi);
        // notifikasi pengguna/toko lain = 404.
        $notification = AppNotification::query()
            ->where('user_id', $user->id)
            ->findOrFail($id);

        if ($notification->read_at === null) {
            $notification->read_at = now();
            $notification->save();
        }

        return ApiResponse::success([
            'notification' => $notification->toApiArray(),
            'unread_count' => $this->notifications->unreadCountFor((int) $user->id),
        ]);
    }

    public function readAll(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $updated = AppNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::success([
            'updated' => $updated,
            'unread_count' => $this->notifications->unreadCountFor((int) $user->id),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class RealtimeConfigController extends Controller
{
    /**
     * Konfigurasi realtime (Reverb) untuk klien yang sudah login.
     *
     * Klien tidak lagi menanam REVERB_APP_KEY sendiri: key diambil dari
     * konfigurasi server saat ini, jadi pindah server/ganti key di .env
     * server langsung diikuti klien tanpa build ulang. Yang dikembalikan
     * hanya app key (kunci publik klien WebSocket); REVERB_APP_SECRET
     * tidak pernah ikut dikirim.
     */
    public function __invoke(): JsonResponse
    {
        $key = config('broadcasting.connections.reverb.key')
            ?: config('reverb.apps.apps.0.key');

        return ApiResponse::success([
            'reverb_app_key' => is_string($key) && $key !== '' ? $key : null,
        ]);
    }
}

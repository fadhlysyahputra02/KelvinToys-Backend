<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Dashboard admin: grafik penjualan 7 hari terakhir, stok menipis,
 * pekerjaan yang menunggu, produk terlaris, dan penjualan terakhir
 * untuk toko administrator yang sedang login.
 */
class AdminDashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
    ) {}

    public function __invoke(): JsonResponse
    {
        return ApiResponse::success($this->dashboard->adminDashboard());
    }
}

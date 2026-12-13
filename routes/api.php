<?php

use App\Http\Controllers\Api\V1\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\SalesController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    Route::prefix('auth')->group(function (): void {
        Route::middleware('throttle:auth-login')->group(function (): void {
            Route::post('/web/login', [AuthController::class, 'webLogin']);
            Route::post('/mobile/login', [AuthController::class, 'mobileLogin']);
        });

        Route::middleware(['auth:sanctum', 'auth.session_valid'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::prefix('products')
        ->middleware(['auth:sanctum', 'auth.session_valid'])
        ->group(function (): void {
            Route::get('/', [ProductController::class, 'index']);
            Route::get('/{id}', [ProductController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('admin/products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/similar-candidates', [AdminProductController::class, 'similarCandidates']);
            Route::post('/', [AdminProductController::class, 'store']);
            Route::patch('/{id}', [AdminProductController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [AdminProductController::class, 'updateStatus'])->whereNumber('id');
        });

    Route::prefix('customers')
        ->middleware(['auth:sanctum', 'auth.session_valid'])
        ->group(function (): void {
            Route::get('/', [CustomerController::class, 'index']);
            Route::get('/{id}', [CustomerController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('admin/customers')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/similar-candidates', [AdminCustomerController::class, 'similarCandidates']);
            Route::post('/', [AdminCustomerController::class, 'store']);
            Route::patch('/{id}', [AdminCustomerController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [AdminCustomerController::class, 'updateStatus'])->whereNumber('id');
        });

    Route::prefix('admin/sales')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [SalesController::class, 'index']);
            Route::post('/', [SalesController::class, 'store']);
            Route::patch('/{id}', [SalesController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [SalesController::class, 'updateStatus'])->whereNumber('id');
            Route::post('/{id}/reset-password', [SalesController::class, 'resetPassword'])->whereNumber('id');
        });
});

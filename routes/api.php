<?php

use App\Http\Controllers\Api\UserApiController;
use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\AbsensiApiController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Auth Routes
Route::post('/login', [AuthApiController::class, 'login']);

Route::middleware(['auth:sanctum', 'not.mitra'])->group(function () {
    Route::get('/me', [AuthApiController::class, 'me']);
    Route::post('/logout', [AuthApiController::class, 'logout']);
    
    // Absensi Routes
    Route::prefix('absensi')->group(function () {
        Route::get('/history', [AbsensiApiController::class, 'history']);
        Route::get('/statistik', [AbsensiApiController::class, 'statistik']);
        Route::post('/masuk', [AbsensiApiController::class, 'masuk']);
        Route::post('/pulang', [AbsensiApiController::class, 'pulang']);
    });

    // Izin Routes
    Route::prefix('izin')->group(function () {
        Route::get('/jenis', [\App\Http\Controllers\Api\IzinApiController::class, 'jenisIzin']);
        Route::get('/', [\App\Http\Controllers\Api\IzinApiController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\IzinApiController::class, 'store']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\IzinApiController::class, 'cancel']);
        // Admin routes
        Route::get('/admin/list', [\App\Http\Controllers\Api\IzinApiController::class, 'adminIndex']);
        Route::post('/admin/{id}/approve', [\App\Http\Controllers\Api\IzinApiController::class, 'approve']);
        Route::post('/admin/{id}/reject', [\App\Http\Controllers\Api\IzinApiController::class, 'reject']);
    });

    // Profile Routes
    Route::prefix('profile')->group(function () {
        Route::post('/update', [\App\Http\Controllers\Api\ProfileApiController::class, 'update']);
        Route::post('/password', [\App\Http\Controllers\Api\ProfileApiController::class, 'updatePassword']);
    });

    // Informasi Routes
    Route::prefix('informasi')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\InformasiApiController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\InformasiApiController::class, 'show']);
    });
});

// User API Routes
Route::prefix('users')->middleware(['auth:sanctum', 'not.mitra'])->group(function () {
    Route::get('/', [UserApiController::class, 'index']);
    Route::get('/{id}', [UserApiController::class, 'show']);
});

// Telegram Webhook
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle']);

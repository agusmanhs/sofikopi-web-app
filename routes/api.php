<?php

use App\Http\Controllers\Api\UserApiController;
use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\AbsensiApiController;
use App\Http\Controllers\Api\RekapAbsensiApiController;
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

        // Rekap semua pegawai: hak akses sama dengan halaman rekap di web
        Route::prefix('rekap')->name('api.absensi.rekap.')->middleware('check.permission:absensi.rekap')->group(function () {
            Route::get('/', [RekapAbsensiApiController::class, 'index'])->name('index');
            Route::get('/{pegawai}', [RekapAbsensiApiController::class, 'show'])->whereNumber('pegawai')->name('show');
        });
    });

    // Izin Routes
    Route::prefix('izin')->group(function () {
        Route::get('/jenis', [\App\Http\Controllers\Api\IzinApiController::class, 'jenisIzin']);
        Route::get('/', [\App\Http\Controllers\Api\IzinApiController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\IzinApiController::class, 'store']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\IzinApiController::class, 'cancel']);
        // Admin routes. Nama route wajib ada: CheckPermission memetakan segmen terakhirnya ke aksi CRUD.
        Route::prefix('admin')->name('api.izin.admin.')->middleware('check.permission:izin.admin')->group(function () {
            Route::get('/list', [\App\Http\Controllers\Api\IzinApiController::class, 'adminIndex'])->name('index');
            Route::post('/{id}/approve', [\App\Http\Controllers\Api\IzinApiController::class, 'approve'])->name('approve');
            Route::post('/{id}/reject', [\App\Http\Controllers\Api\IzinApiController::class, 'reject'])->name('reject');
        });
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
Route::prefix('users')->name('api.users.')->middleware(['auth:sanctum', 'not.mitra', 'check.permission:user.index'])->group(function () {
    Route::get('/', [UserApiController::class, 'index'])->name('index');
    Route::get('/{id}', [UserApiController::class, 'show'])->name('show');
});

// Telegram Webhook
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle']);

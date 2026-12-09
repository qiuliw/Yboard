<?php

use Illuminate\Support\Facades\Route;
use Plugin\RealName\Controllers\GuestController;
use Plugin\RealName\Controllers\RealNameController;
use Plugin\RealName\Controllers\SessionLimitController;

Route::prefix('api/v1')->group(function () {
    Route::middleware('user')->group(function () {
        Route::get('/user/realName/status', [RealNameController::class, 'status']);
        Route::post('/user/realName/preconsult', [RealNameController::class, 'preconsult']);
    });

    Route::get('/guest/realName/callback', [GuestController::class, 'callback']);
    Route::get('/guest/realName/certify', [GuestController::class, 'certify']);
});

Route::prefix('api/v1/admin/real-name')->middleware(['admin', 'log'])->group(function () {
    Route::get('/login-session-limit', [SessionLimitController::class, 'show']);
    Route::put('/login-session-limit', [SessionLimitController::class, 'update']);
});

<?php

use Illuminate\Support\Facades\Route;
use Plugin\ClientBootstrap\Controllers\BootstrapController;
use Plugin\ClientBootstrap\Controllers\ClientPackageController;

Route::get('/api/v1/guest/bootstrap', [BootstrapController::class, 'show'])
    ->middleware('throttle:120,1');

Route::prefix('/api/v1/admin/client-packages')->middleware(['admin', 'log'])->group(function () {
    Route::get('/', [ClientPackageController::class, 'index']);
    Route::post('/', [ClientPackageController::class, 'start']);
    Route::put('/{id}', [ClientPackageController::class, 'append'])->whereUuid('id');
    Route::post('/{id}/publish', [ClientPackageController::class, 'publish'])->whereUuid('id');
    Route::delete('/{id}', [ClientPackageController::class, 'discard'])->whereUuid('id');
});

Route::get('/client-downloads/{id}/{name}', [ClientPackageController::class, 'download'])
    ->whereUuid('id')->where('name', 'mili-[0-9]+\.[0-9]+\.[0-9]+-(macos-(arm64|x64)\.dmg|windows-(x64|arm64)\.(zip|exe)|android-arm64\.apk)');

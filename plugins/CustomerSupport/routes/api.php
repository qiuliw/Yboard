<?php

use Illuminate\Support\Facades\Route;
use Plugin\CustomerSupport\Controllers\SupportController;
use Plugin\CustomerSupport\SupportChat;

Route::prefix(SupportChat::BASE_PATH)->group(function () {
    Route::get('/files/shared/{id}', [
        'as' => 'lemon-support.shared-file',
        'uses' => SupportController::class . '@sharedFile',
    ])->whereNumber('id')->middleware('signed:relative');

    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
        Route::get('/messages', [SupportController::class, 'history']);
        Route::post('/messages', [SupportController::class, 'send']);
        Route::get('/messages/unread', [SupportController::class, 'unread']);
        Route::post('/messages/mark-read', [SupportController::class, 'markRead']);
        Route::post('/files/upload', [SupportController::class, 'upload']);
        Route::post('/files/upload-multiple', [SupportController::class, 'uploadMultiple']);
        Route::post('/files/send-with-attachment', [SupportController::class, 'send']);
        Route::get('/files/{id}', [SupportController::class, 'file'])->whereNumber('id');
        Route::get('/files/{id}/info', [SupportController::class, 'fileInfo'])->whereNumber('id');
    });
});

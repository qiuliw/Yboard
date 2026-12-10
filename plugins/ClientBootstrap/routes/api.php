<?php

use Illuminate\Support\Facades\Route;
use Plugin\ClientBootstrap\Controllers\BootstrapController;

Route::get('/api/v1/guest/bootstrap', [BootstrapController::class, 'show'])
    ->middleware('throttle:120,1');

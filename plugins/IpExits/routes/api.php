<?php

use Illuminate\Support\Facades\Route;
use Plugin\IpExits\Controllers\AdminPageController;
use Plugin\IpExits\Controllers\EgressMachineController;
use Plugin\IpExits\Controllers\FulfillmentController;
use Plugin\IpExits\Controllers\FulfillmentPolicyController;
use Plugin\IpExits\Controllers\IngressServerController;
use Plugin\IpExits\Controllers\LatencyController;
use Plugin\IpExits\Controllers\ProcurementController;

Route::prefix('api/v1/ip-exits')->middleware(['admin', 'log'])->group(function () {
    Route::get('/admin-data', [AdminPageController::class, 'data']);
    Route::post('/egress-machines', [EgressMachineController::class, 'deploy'])->middleware('throttle:8,1');
    Route::get('/egress-machines/{machineId}/tasks', [EgressMachineController::class, 'tasks'])->whereUuid('machineId');
    Route::post('/egress-machines/{machineId}/tasks', [EgressMachineController::class, 'queue'])->whereUuid('machineId');
    Route::put('/machines/{machineId}/ingress', [IngressServerController::class, 'save'])->whereNumber('machineId');
    Route::get('/policies', [FulfillmentPolicyController::class, 'index']);
    Route::put('/policies', [FulfillmentPolicyController::class, 'save']);
    Route::delete('/policies/{policyId}', [FulfillmentPolicyController::class, 'delete']);
    Route::post('/fulfillment/jobs/{jobId}/retry', [FulfillmentController::class, 'retry']);
    Route::post('/fulfillment/jobs/{jobId}/provision', [FulfillmentController::class, 'provision']);
    Route::put('/providers', [ProcurementController::class, 'saveProvider']);
    Route::post('/providers/{providerId}/sync', [ProcurementController::class, 'syncProvider']);
    Route::post('/inventory/purchase', [ProcurementController::class, 'purchaseInventory']);
    Route::post('/inventory/{resourceId}/assign-user', [ProcurementController::class, 'assignInventoryToUser'])->whereUuid('resourceId');
    Route::post('/inventory/{resourceId}/share', [ProcurementController::class, 'shareInventory'])->whereUuid('resourceId');
    Route::put('/inventory/{resourceId}/share', [ProcurementController::class, 'updateSharedInventory'])->whereUuid('resourceId');
    Route::delete('/inventory/{resourceId}/share', [ProcurementController::class, 'removeSharedInventory'])->whereUuid('resourceId');
    Route::post('/requests/{requestId}/purchase', [ProcurementController::class, 'purchase']);
    Route::post('/requests/{requestId}/purchase/resolve', [ProcurementController::class, 'resolvePurchase']);
});

Route::get('/api/v1/user/ip-route-latencies', [LatencyController::class, 'routeLatencies'])->middleware('user');

Route::post('/api/v1/ip-exits/agents/{machineId}/sync', [EgressMachineController::class, 'sync'])
    ->whereUuid('machineId')->middleware('throttle:60,1');

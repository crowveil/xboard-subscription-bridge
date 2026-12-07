<?php

use Illuminate\Support\Facades\Route;
use Plugin\ExternalNodeBridge\Controllers\AdminController;

// Admin middleware resolves the existing Sanctum administrator token.
// No public diagnostics, alternate user tokens or unauthenticated refresh route.
Route::prefix('api/v1/external-node-bridge/admin')->middleware('admin')->group(function () {
    Route::get('session', [AdminController::class, 'session']);
    Route::get('settings', [AdminController::class, 'settings']);
    Route::post('settings', [AdminController::class, 'save']);
    Route::post('debug', [AdminController::class, 'debug']);
    Route::get('overview', [AdminController::class, 'overview']);
    Route::get('preview', [AdminController::class, 'preview']);
    Route::get('status', [AdminController::class, 'status']);
    Route::get('export', [AdminController::class, 'export']);
    Route::post('preflight', [AdminController::class, 'preflight']);
    Route::post('cf-helper', [AdminController::class, 'cfHelper']);
    Route::post('refresh', [AdminController::class, 'refresh']);
    Route::post('airport', [AdminController::class, 'airport']);
    Route::post('airport-sync', [AdminController::class, 'airportSync']);
    Route::get('accounts', [AdminController::class, 'accounts']);
    Route::post('account-save', [AdminController::class, 'accountSave']);
    Route::post('account-action', [AdminController::class, 'accountAction']);
    Route::post('notifications', [AdminController::class, 'notifications']);
});

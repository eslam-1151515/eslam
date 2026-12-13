<?php

use App\Http\Controllers\Api\MoyasarWebhookController;
use App\Http\Controllers\Api\TabbyWebhookController;
use App\Http\Controllers\Api\TamaraWebhookController;
use App\Http\Controllers\Api\TapWebhookController;
use Illuminate\Support\Facades\Route;

// Saudi Payment Gateways Webhooks (prefixed with /api via routes/api.php)
Route::post('/webhooks/moyasar', [MoyasarWebhookController::class, 'handle'])->name('api.webhooks.moyasar');
Route::post('/webhooks/tap', [TapWebhookController::class, 'handle'])->name('api.webhooks.tap');
Route::post('/webhooks/tamara', [TamaraWebhookController::class, 'handle'])->name('api.webhooks.tamara');
Route::post('/webhooks/tabby', [TabbyWebhookController::class, 'handle'])->name('api.webhooks.tabby');

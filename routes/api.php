<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Api\v1\ProductController;
use App\Http\Controllers\Api\v1\OrderController as ApiOrderController;
use App\Http\Controllers\Api\v1\CategoryController;
use App\Http\Controllers\Api\v1\CustomerController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Orders API endpoint (no authentication required) - للواجهة الأمامية مع حماية البوتات والـ Rate Limit
Route::post('/orders', [OrderController::class, 'storeApi'])
    ->middleware([\App\Http\Middleware\IdentifyTenant::class, \App\Http\Middleware\GhostOrderBlockerMiddleware::class, 'throttle:60,1'])
    ->name('api.orders.store');

// Meta WhatsApp Webhook endpoints (Verification challenge + Event callbacks)
use App\Http\Controllers\Api\WhatsAppWebhookController;
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('api.webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])->name('api.webhooks.whatsapp.handle');

// Paymob Transaction Processed Webhook
use App\Http\Controllers\Api\PaymobWebhookController;
Route::post('/webhooks/paymob', [PaymobWebhookController::class, 'handle'])->name('api.webhooks.paymob');

// Kashier Payment Webhook
use App\Http\Controllers\Api\KashierWebhookController;
Route::post('/webhooks/kashier', [KashierWebhookController::class, 'handle'])->name('api.webhooks.kashier');

// J&T Express Shipping Status Webhook
use App\Http\Controllers\Api\JntWebhookController;
Route::post('/webhooks/jnt', [JntWebhookController::class, 'handle'])->name('api.webhooks.jnt');

// Saudi Payment Gateways Webhooks
require __DIR__.'/saudi_gateways.php';

// Health check endpoint (no authentication required)
use App\Http\Controllers\Api\HealthCheckController;
Route::get('/health', [HealthCheckController::class, 'check'])->name('api.health');

// ============================================================
// API v1 - يتطلب مفتاح API في Authorization header
// ============================================================
Route::prefix('v1')->name('api.v1.')->middleware(['auth.apikey', 'throttle:api'])->group(function () {
    Route::apiResource('products', ProductController::class);
    Route::apiResource('orders', ApiOrderController::class);
    Route::apiResource('categories', CategoryController::class);
    Route::apiResource('customers', CustomerController::class);

    // Inbound Order Webhook endpoint (Dedicated alias for creating orders externally)
    Route::post('webhooks/orders', [ApiOrderController::class, 'store'])->name('webhooks.orders.store');

    // Store metadata endpoints for external integrations
    Route::get('governorates', [ApiOrderController::class, 'governorates'])->name('governorates.index');
    Route::get('store-info', [ApiOrderController::class, 'storeInfo'])->name('store.info');
});
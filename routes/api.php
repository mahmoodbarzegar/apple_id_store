<?php

use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}', [ProductController::class, 'show']);


Route::middleware('auth:sanctum')->group(function () {
    Route::post('/orders', [CheckoutController::class, 'store'])->middleware('throttle:checkout');
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);
});

// Payment gateway hits this directly - no user session, auth happens via
// HMAC signature verification inside the controller instead.
Route::post('/webhooks/payment', [PaymentWebhookController::class, 'handle']) ->middleware('throttle:webhook');

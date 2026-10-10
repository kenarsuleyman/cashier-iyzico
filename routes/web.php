<?php

use CashierIyzico\Http\Controllers\CallbackController;
use CashierIyzico\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post('webhook', [WebhookController::class, 'handleWebhook'])->name('webhook');

// iyzico POSTs to these URLs from the customer's browser after a hosted flow completes.
Route::post('callback/3ds', [CallbackController::class, 'threeds'])->name('callback.3ds');
Route::post('callback/checkout', [CallbackController::class, 'checkout'])->name('callback.checkout');
Route::post('callback/subscription', [CallbackController::class, 'subscription'])->name('callback.subscription');
Route::post('callback/card-update', [CallbackController::class, 'cardUpdate'])->name('callback.card-update');

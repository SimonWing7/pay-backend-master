<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The old mobile-app API (/api/v1/app/*: device login, signup, OTP, payment
// flow events) was removed. It came from the original NymCard open-finance app,
// Edfundo Pay has no mobile app, and the endpoints let anyone create an account
// and change a payment's status before the ownership check ran. Payments are
// created and confirmed only by the hosted checkout, the Lean and NymCard
// webhooks, and the merchant API below.

// NymCard Webhook (public endpoint, no auth required)
Route::post('/webhooks/nymcard', [App\Http\Controllers\Api\NymCardWebhookController::class, 'handle'])
    ->name('webhooks.nymcard');

// Public, unauthenticated bank list — used by our own hosted checkout page
// and by merchants' own checkout UIs (Magento, custom platforms) so the
// "supported banks" list is never hand-maintained per merchant.
Route::get('/v1/banks', [App\Http\Controllers\Api\BanksController::class, 'index'])
    ->middleware('throttle:60,1')
    ->name('banks.index');

// -----------------------------------------------------------------------
// Merchant REST API — authenticated with API keys (Authorization: Bearer epk_live_…)
// -----------------------------------------------------------------------
Route::prefix('v1')->name('merchant.api.')->middleware(['merchant.api.auth', 'throttle:600,1'])->group(function () {
    // Payment links
    Route::post('/payment-links',        [App\Http\Controllers\Api\MerchantApiController::class, 'createPaymentLink'])->name('payment-links.create');
    Route::get('/payment-links/{uuid}',  [App\Http\Controllers\Api\MerchantApiController::class, 'getPaymentLink'])->name('payment-links.show');

    // Payments
    Route::get('/payments',              [App\Http\Controllers\Api\MerchantApiController::class, 'listPayments'])->name('payments.index');
});


// ── Referral webhooks (fired by the Edfundo app) ──────────────────────────────
Route::middleware(['referral.signature'])->group(function () {
    Route::post('/referral/registered',   [App\Http\Controllers\Api\ReferralWebhookController::class, 'registered']);
    Route::post('/referral/subscribed',   [App\Http\Controllers\Api\ReferralWebhookController::class, 'subscribed']);
    Route::post('/referral/credit-issued',[App\Http\Controllers\Api\ReferralWebhookController::class, 'creditIssued']);
});

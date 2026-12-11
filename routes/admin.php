<?php

use Illuminate\Support\Facades\Route;

// Admin login routes (public)
Route::get('/admin/login', [App\Http\Controllers\Admin\AdminController::class, 'showLoginForm'])->name('admin.login');
Route::post('/admin/login', [App\Http\Controllers\Admin\AdminController::class, 'login'])->middleware('throttle:5,1')->name('admin.login.post');
Route::post('/admin/logout', [App\Http\Controllers\Admin\AdminController::class, 'logout'])->name('admin.logout');

// 2FA login challenge (public route — reached mid-login, before the admin
// session exists; gated on the pending-id session key set by
// AdminController::login(), not by auth:admin middleware).
Route::get('/admin/two-factor/challenge', [App\Http\Controllers\Admin\TwoFactorController::class, 'showChallenge'])->name('admin.two-factor.challenge');
Route::post('/admin/two-factor/challenge', [App\Http\Controllers\Admin\TwoFactorController::class, 'verifyChallenge'])->middleware('throttle:5,1')->name('admin.two-factor.challenge.post');

// Accepting an admin invite (public — the invitee has no admin session yet,
// gated on the invite_token itself, not auth:admin).
Route::get('/admin/invite/{token}', [App\Http\Controllers\Admin\AdminUserController::class, 'showInvite'])->name('admin.invite.show');
Route::post('/admin/invite/{token}', [App\Http\Controllers\Admin\AdminUserController::class, 'acceptInvite'])->middleware('throttle:10,1')->name('admin.invite.accept');

// Admin protected routes
Route::middleware(['auth:admin', 'admin.require-2fa-invite'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [App\Http\Controllers\Admin\AdminController::class, 'dashboard'])->name('dashboard');

    // Admin users — invite/remove (see App\Http\Controllers\Admin\AdminUserController).
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\AdminUserController::class, 'index'])->name('index');
        Route::get('/create', [App\Http\Controllers\Admin\AdminUserController::class, 'create'])->name('create');
        Route::post('/store', [App\Http\Controllers\Admin\AdminUserController::class, 'store'])->name('store');
        Route::delete('/{id}', [App\Http\Controllers\Admin\AdminUserController::class, 'destroy'])->name('destroy');
    });

    // Merchants management
    Route::prefix('merchants')->name('merchants.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\MerchantController::class, 'index'])->name('index');
        Route::get('/create', [App\Http\Controllers\Admin\MerchantController::class, 'create'])->name('create');
        Route::post('/store', [App\Http\Controllers\Admin\MerchantController::class, 'store'])->name('store');
        Route::get('/{id}', [App\Http\Controllers\Admin\MerchantController::class, 'show'])->name('show');
        Route::get('/{id}/edit', [App\Http\Controllers\Admin\MerchantController::class, 'edit'])->name('edit');
        Route::put('/{id}', [App\Http\Controllers\Admin\MerchantController::class, 'update'])->name('update');
        Route::post('/{id}/onboarding/approve', [App\Http\Controllers\Admin\MerchantOnboardingController::class, 'approve'])->name('onboarding.approve');
        Route::post('/{id}/onboarding/changes', [App\Http\Controllers\Admin\MerchantOnboardingController::class, 'requestChanges'])->name('onboarding.changes');
        Route::post('/{id}/welcome', [App\Http\Controllers\Admin\MerchantOnboardingController::class, 'welcome'])->name('welcome');
        Route::get('/{id}/onboarding/documents/{type}', [App\Http\Controllers\Admin\MerchantOnboardingController::class, 'document'])->name('onboarding.document');
        Route::post('/{id}/toggle-active', [App\Http\Controllers\Admin\MerchantController::class, 'toggleActive'])->name('toggle-active');
        Route::post('/{id}/two-factor/reset', [App\Http\Controllers\Admin\MerchantTwoFactorController::class, 'reset'])->name('two-factor.reset');
        Route::delete('/{id}', [App\Http\Controllers\Admin\MerchantController::class, 'delete'])->name('delete');

        // Legal entities (companies/trade licenses) under a merchant — see
        // App\Models\MerchantEntity.
        Route::post('/{merchantId}/entities', [App\Http\Controllers\Admin\MerchantEntityController::class, 'store'])->name('entities.store');
        Route::put('/{merchantId}/entities/{entityId}', [App\Http\Controllers\Admin\MerchantEntityController::class, 'update'])->name('entities.update');
        Route::delete('/{merchantId}/entities/{entityId}', [App\Http\Controllers\Admin\MerchantEntityController::class, 'destroy'])->name('entities.destroy');
    });

    // Monthly Edfundo fee billing — statements, card charges and resolving problems
    Route::prefix('billing')->name('billing.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\BillingController::class, 'index'])->name('index');
        Route::post('/statements/{id}/retry', [App\Http\Controllers\Admin\BillingController::class, 'retry'])->name('retry');
        Route::post('/statements/{id}/paid', [App\Http\Controllers\Admin\BillingController::class, 'markPaid'])->name('paid');
        Route::post('/statements/{id}/void', [App\Http\Controllers\Admin\BillingController::class, 'void'])->name('void');
        Route::post('/merchants/{merchantId}/past-statements', [App\Http\Controllers\Admin\BillingController::class, 'issuePast'])->name('past');
    });

    // Create a Lean payment destination directly from the dashboard —
    // replaces the manual Tinker script previously used for this.
    Route::prefix('lean-destinations')->name('lean-destinations.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\LeanDestinationController::class, 'create'])->name('create');
        Route::post('/', [App\Http\Controllers\Admin\LeanDestinationController::class, 'store'])->name('store');
    });

    Route::get('/invoices', [App\Http\Controllers\Admin\InvoiceController::class, 'index'])->name('invoices.index');

    // Payments management
    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\PaymentController::class, 'index'])->name('index');
        Route::get('/export/csv', [App\Http\Controllers\Admin\PaymentController::class, 'exportCsv'])->name('export.csv');
        Route::get('/{id}', [App\Http\Controllers\Admin\PaymentController::class, 'show'])->name('show');
        Route::post('/{id}/confirm', [App\Http\Controllers\Admin\PaymentController::class, 'confirm'])->name('confirm');
        Route::post('/{id}/reject', [App\Http\Controllers\Admin\PaymentController::class, 'reject'])->name('reject');
        Route::post('/{id}/resend-webhook', [App\Http\Controllers\Admin\PaymentController::class, 'resendWebhook'])->name('resend_webhook');
    });
    
    // App Users management
    Route::prefix('app-users')->name('app_users.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\AppUserController::class, 'index'])->name('index');
        Route::get('/{id}', [App\Http\Controllers\Admin\AppUserController::class, 'show'])->name('show');
    });

    // Referrals management
    Route::prefix('referrals')->name('referrals.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\ReferralController::class, 'index'])->name('index');
        Route::get('/export', [App\Http\Controllers\Admin\ReferralController::class, 'export'])->name('export');
        Route::post('/{id}/settle', [App\Http\Controllers\Admin\ReferralController::class, 'settle'])->name('settle');
        Route::get('/import', [App\Http\Controllers\Admin\ReferralImportController::class, 'show'])->name('import');
        Route::post('/import', [App\Http\Controllers\Admin\ReferralImportController::class, 'import'])->name('import.store');
        Route::get('/create', [App\Http\Controllers\Admin\ReferralController::class, 'create'])->name('create');
        Route::post('/store', [App\Http\Controllers\Admin\ReferralController::class, 'store'])->name('store');
    });

    // Two-factor authentication settings (managing your own 2FA)
    Route::prefix('two-factor')->name('two-factor.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\TwoFactorController::class, 'index'])->name('index');
        Route::get('/setup', [App\Http\Controllers\Admin\TwoFactorController::class, 'showSetup'])->name('setup');
        Route::post('/confirm', [App\Http\Controllers\Admin\TwoFactorController::class, 'confirmSetup'])->name('confirm');
        Route::post('/disable', [App\Http\Controllers\Admin\TwoFactorController::class, 'disable'])->name('disable');
        Route::post('/recovery-codes', [App\Http\Controllers\Admin\TwoFactorController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
    });
});

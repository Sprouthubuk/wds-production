<?php

use App\Http\Controllers\Api\Admin;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\FreeEntryController;
use App\Http\Controllers\Api\EngagementController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PublicController;
use Illuminate\Support\Facades\Route;

// Rate limits (throttle:{name}): App\Support\ApiRateLimits. Never an inline throttle:N,M: those all share one counter.

// Public
Route::get('/competitions', [PublicController::class, 'competitions']);
Route::get('/competitions/{slug}', [PublicController::class, 'competition']);
Route::get('/upcoming', [PublicController::class, 'upcoming']);
Route::get('/upcoming/{slug}', [PublicController::class, 'upcomingBySlug']);
Route::get('/preview/{token}', [PublicController::class, 'preview'])->middleware('throttle:preview');
Route::get('/winners', [PublicController::class, 'winners']);
Route::get('/draws', [PublicController::class, 'draws']);
Route::get('/draws/lookup', [PublicController::class, 'lookup'])->middleware('throttle:draw-lookup');
Route::get('/draws/{draw}/certificate', [PublicController::class, 'certificate'])->name('draws.certificate');
Route::get('/settings', [PublicController::class, 'settings']);

Route::middleware('throttle:sign-in')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
});
Route::post('/launch-alerts/unsubscribe/{token}', [EngagementController::class, 'unsubscribe'])->middleware('throttle:unsubscribe');
Route::middleware('throttle:forms')->group(function () {
    Route::post('/newsletter', [EngagementController::class, 'newsletter']);
    Route::post('/contact', [EngagementController::class, 'contact']);
});

// The basket's price and availability check: per line, the price and whether it can be entered now
// ("not open yet" for a coming-soon competition). Checkout refuses the same lines whatever this says.
Route::post('/basket/quote', [PublicController::class, 'basketQuote'])->middleware('throttle:basket');

// The "Confirm your email" link (signed; lands on the website's account page)
Route::get('/auth/verify-email/{user}/{hash}', [EmailVerificationController::class, 'verify'])->name('auth.verify-email')->middleware(['signed', 'throttle:verify-email']);

// Checkout (guest or signed in) and order confirmation
Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout');
Route::get('/orders/{reference}', [CheckoutController::class, 'show']);

// Payments
Route::post('/payments/webhook', [PaymentController::class, 'webhook'])->name('payments.webhook');
// Cashflows notifications: ?token=CASHFLOWS_WEBHOOK_TOKEN, then the status is always re-queried from Cashflows.
Route::post('/payments/cashflows/notify', [PaymentController::class, 'cashflows'])->name('payments.cashflows')->middleware('throttle:cashflows');
Route::get('/payments/fake', [PaymentController::class, 'fake'])->name('payments.fake'); // signature checked in the controller

// Signed-in customer
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [MeController::class, 'show']);
    Route::put('/me', [MeController::class, 'update']);
    Route::get('/me/entries', [MeController::class, 'entries']);
    Route::get('/me/orders', [MeController::class, 'orders']);
    Route::get('/me/allowance/{slug}', [MeController::class, 'allowance']);
    Route::post('/me/limits', [MeController::class, 'limits']);
    Route::post('/me/break', [MeController::class, 'takeBreak']);
    Route::post('/me/self-exclude', [MeController::class, 'selfExclude']);
    Route::post('/me/close', [MeController::class, 'close']);
    Route::post('/me/verification', [MeController::class, 'verification']);
    Route::post('/me/verify-email', [EmailVerificationController::class, 'resend'])->middleware('throttle:verify-email-resend');
    // A free competition (£0): one online entry per verified account. No basket, no payment.
    Route::post('/competitions/{competition}/free-entry', [FreeEntryController::class, 'store'])->middleware('throttle:free-entry');
});

// Staff (event sales + postal logging)
Route::prefix('admin')->middleware(['auth:sanctum', 'role:staff'])->group(function () {
    Route::get('/environment', [Admin\ShellController::class, 'environment']);
    Route::get('/event-sales/competitions', [Admin\EventSaleController::class, 'competitions']);
    Route::post('/event-sales', [Admin\EventSaleController::class, 'store']);
    Route::get('/event-sales/summary', [Admin\EventSaleController::class, 'summary']);
    Route::get('/postal', [Admin\PostalController::class, 'index']);
    Route::get('/postal/competitions', [Admin\PostalController::class, 'competitions']);
    Route::post('/postal', [Admin\PostalController::class, 'store']);
});

// Admin
Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin'])->group(function () {
    Route::get('/search', [Admin\ShellController::class, 'search']);
    Route::get('/dashboard', Admin\DashboardController::class);
    Route::get('/reports/summary', [Admin\ReportController::class, 'summary']);
    Route::get('/reports/{type}.csv', [Admin\ReportController::class, 'export']);

    Route::get('/competitions', [Admin\CompetitionController::class, 'index']);
    Route::post('/competitions', [Admin\CompetitionController::class, 'store']);
    Route::get('/competitions/{competition}', [Admin\CompetitionController::class, 'show']);
    Route::put('/competitions/{competition}', [Admin\CompetitionController::class, 'update']);
    Route::post('/competitions/{competition}/publish', [Admin\CompetitionController::class, 'publish']);
    Route::post('/competitions/{competition}/extend', [Admin\CompetitionController::class, 'extend']);
    Route::post('/competitions/{competition}/open', [Admin\CompetitionController::class, 'open']);
    Route::get('/competitions/{competition}/history', [Admin\CompetitionController::class, 'history']);
    Route::get('/launch-alerts', [Admin\LaunchAlertController::class, 'index']);
    Route::get('/launch-alerts/export', [Admin\LaunchAlertController::class, 'export']);
    Route::post('/launch-alerts/test', [Admin\LaunchAlertController::class, 'test'])->middleware('throttle:launch-alert-test');
    Route::get('/competitions/{competition}/preview-link', [Admin\PreviewLinkController::class, 'show']);
    Route::post('/competitions/{competition}/preview-link', [Admin\PreviewLinkController::class, 'store']);
    Route::delete('/competitions/{competition}/preview-link', [Admin\PreviewLinkController::class, 'destroy']);
    Route::post('/uploads/competition-image', [Admin\CompetitionController::class, 'uploadImage']);

    Route::get('/orders', [Admin\OrderController::class, 'index']);
    Route::get('/orders/{order}', [Admin\OrderController::class, 'show']);
    Route::post('/orders/{order}/refunded', [Admin\OrderController::class, 'markRefunded']);
    Route::post('/orders/{order}/refund', [Admin\OrderController::class, 'refund']);
    Route::post('/orders/{order}/withdraw-tickets', [Admin\OrderController::class, 'withdrawTickets']);

    // Entrants: who entered what, one row per person (admin only: personal data; read only).
    Route::get('/entrants', [Admin\EntrantController::class, 'index']);
    Route::get('/entrants.csv', [Admin\EntrantController::class, 'export']);
    Route::get('/customers', [Admin\CustomerController::class, 'index']);
    Route::get('/customers/{user}', [Admin\CustomerController::class, 'show']);
    Route::post('/customers/{user}/credit', [Admin\CustomerController::class, 'addCredit']);
    Route::post('/customers/{user}/suspend', [Admin\CustomerController::class, 'setSuspended']);
    Route::get('/harm-flags', [Admin\HarmFlagController::class, 'index']);
    Route::post('/harm-flags/{flag}', [Admin\HarmFlagController::class, 'act']);
    Route::post('/customers/{user}/role', [Admin\CustomerController::class, 'setRole']);
    Route::get('/verifications', [Admin\CustomerController::class, 'verifications']);
    Route::get('/verifications/{verification}/{which}', [Admin\CustomerController::class, 'verificationFile']);
    Route::post('/verifications/{verification}', [Admin\CustomerController::class, 'reviewVerification']);

    // Draws run on Verity (verity:process-due). Admins see the state and publish the result; nothing here changes one.
    Route::get('/draws', [Admin\DrawController::class, 'index']);
    Route::get('/draws/{draw}/entries.csv', [Admin\DrawController::class, 'entries']);
    Route::post('/draws/{draw}/publish', [Admin\DrawController::class, 'publish']);
    Route::post('/draws/{draw}/reveal-redraw', [Admin\DrawController::class, 'revealRedraw']);
    Route::post('/competitions/{competition}/close-now', [Admin\DrawController::class, 'closeNow']);
    Route::post('/competitions/{competition}/close-entries', [Admin\DrawController::class, 'closeEntries']);
    Route::post('/competitions/{competition}/external-result', [Admin\DrawController::class, 'externalResult']);
    Route::get('/competitions/{competition}/reveal', [Admin\DrawController::class, 'reveal']);
    Route::post('/competitions/{competition}/draw-tool', [Admin\DrawController::class, 'drawTool']);
    Route::get('/competitions/{competition}/chip-sheet', [Admin\DrawController::class, 'chipSheet']);

    Route::get('/winners', [Admin\WinnerController::class, 'index']);
    Route::post('/winners', [Admin\WinnerController::class, 'store']);
    Route::put('/winners/{winner}', [Admin\WinnerController::class, 'update']);
    // Permanent and public (Verity's audit chain). There is no separate redraw route: a redraw is chosen
    // at the forfeit and committed to a future drand round there and then (protocol R2).
    Route::post('/winners/{winner}/forfeit', [Admin\WinnerController::class, 'forfeit']);
    Route::post('/winners/{winner}/announce', [Admin\WinnerController::class, 'announce']);   // "Send winner email now"
    Route::post('/winners/{winner}/contacted', [Admin\WinnerController::class, 'contacted']);
    Route::post('/winners/{winner}/image', [Admin\WinnerController::class, 'uploadImage']);

    Route::get('/promotions', [Admin\PromotionController::class, 'index']);
    Route::post('/promotions', [Admin\PromotionController::class, 'store']);
    Route::put('/promotions/{code}', [Admin\PromotionController::class, 'update']);

    Route::get('/settings', [Admin\SettingsController::class, 'show']);
    Route::put('/settings', [Admin\SettingsController::class, 'update']);
});

<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Ops\CardSandboxController;
use App\Http\Controllers\Ops\DemoClockController;
use App\Http\Controllers\Ops\DiscrepancyController;
use App\Http\Controllers\Ops\EventController;
use App\Http\Controllers\Ops\PaymentSandboxController;
use App\Http\Controllers\Ops\ReconciliationController;
use App\Http\Controllers\Ops\SandboxController;
use App\Http\Controllers\Owner\CalculationController;
use App\Http\Controllers\Owner\DashboardController;
use App\Http\Controllers\Owner\PaymentController;
use App\Http\Controllers\Owner\TransactionController;
use App\Http\Controllers\Webhooks\IncreaseWebhookController;
use App\Http\Controllers\Webhooks\LithicWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// No login: the signature proves who sent it.
Route::post('webhooks/increase', IncreaseWebhookController::class)->name('webhooks.increase');

Route::post('webhooks/lithic', LithicWebhookController::class)->name('webhooks.lithic');

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:5,1');
});

Route::middleware('auth')->group(function () {
    Route::get('/', fn (Request $request) => to_route(
        $request->user()->role === UserRole::Ops ? 'ops.home' : 'owner.dashboard',
    ))->name('home');

    Route::post('logout', [LoginController::class, 'destroy'])->name('logout');
});

Route::middleware(['auth', 'role:owner'])->prefix('owner')->name('owner.')->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('payments/create', [PaymentController::class, 'create'])->name('payments.create');
    Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');
    Route::get('calculation', CalculationController::class)->name('calculation');
    Route::get('transactions/{transaction}', [TransactionController::class, 'show'])->whereNumber('transaction')->name('transactions.show');
});

Route::middleware(['auth', 'role:ops'])->prefix('ops')->name('ops.')->group(function () {
    Route::view('/', 'ops.home')->name('home');
    Route::get('sandbox', [SandboxController::class, 'show'])->name('sandbox.show');
    Route::post('sandbox/deposit', [SandboxController::class, 'deposit'])->name('sandbox.deposit');
    Route::post('sandbox/fetch', [SandboxController::class, 'fetch'])->name('sandbox.fetch');
    Route::post('payments/{transaction}/complete', [PaymentSandboxController::class, 'complete'])->name('payments.complete');
    Route::post('payments/{transaction}/return', [PaymentSandboxController::class, 'return'])->name('payments.return');
    Route::post('card', [CardSandboxController::class, 'store'])->name('card.store');
    Route::post('card/authorize', [CardSandboxController::class, 'authorizePurchase'])->name('card.authorize');
    Route::post('card/clear', [CardSandboxController::class, 'clear'])->name('card.clear');
    Route::post('card/refund', [CardSandboxController::class, 'refund'])->name('card.refund');
    Route::post('card/fetch', [CardSandboxController::class, 'fetch'])->name('card.fetch');
    Route::get('reconciliation', [ReconciliationController::class, 'index'])->name('reconciliation.index');
    Route::post('reconciliation', [ReconciliationController::class, 'run'])->name('reconciliation.run');
    Route::get('discrepancies/{discrepancy}', [DiscrepancyController::class, 'show'])->name('discrepancies.show');
    Route::post('discrepancies/{discrepancy}', [DiscrepancyController::class, 'resolve'])->name('discrepancies.resolve');
    Route::get('events', [EventController::class, 'index'])->name('events.index');
    Route::post('events/{event}/redeliver', [EventController::class, 'redeliver'])->name('events.redeliver');
    Route::get('demo-clock', [DemoClockController::class, 'show'])->name('demo-clock.show');
    Route::post('demo-clock', [DemoClockController::class, 'advance'])->name('demo-clock.advance');
});

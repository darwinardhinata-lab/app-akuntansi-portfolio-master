<?php

use App\Modules\PaymentPlan\Native\AccountPlanningController;
use App\Modules\PaymentPlan\Native\HistoryArchive;
use App\Modules\PaymentPlan\Native\RequestMutationController;
use App\Modules\PaymentPlan\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

// Web routing retains ERP session and CSRF; controller also enforces default-off flag.
Route::middleware('auth')->prefix('payment-plan/api')->name('payment-plan-v33.')->group(function () {
    Route::get('data', [WorkflowController::class, 'data'])->name('data');
    Route::get('purchase-bills', [WorkflowController::class, 'purchaseBills'])->name('purchase-bills');
    Route::post('request', [WorkflowController::class, 'create'])->name('request');
    Route::post('attachment', [WorkflowController::class, 'attachment'])->name('attachment');
    Route::get('attachment/{id}', [WorkflowController::class, 'download'])->name('download');
    Route::post('action', [WorkflowController::class, 'action'])->name('action');
    Route::post('accounting/payment', [WorkflowController::class, 'accountingPayment'])->name('accounting-payment');
});
Route::get('/payment-plan/bank', [WorkflowController::class, 'workspace'])->middleware('auth')->name('payment-plan-v33.workspace');
Route::get('/payment-plan/bank/idr3/movements', [WorkflowController::class, 'idr3Movements'])->middleware('auth')->name('payment-plan-v33.idr3-movements');
Route::get('/payment-plan/bank/{id}/print', [WorkflowController::class, 'printRequest'])->middleware('auth')->name('payment-plan-v33.print');
Route::get('/payment-plan/archive', HistoryArchive::class)->middleware('auth')->name('payment.archive');

Route::middleware('auth')->prefix('payment-plan/erp/requests')->name('payment.erp.requests.')->group(function () {
    Route::patch('{payment}/accounts', AccountPlanningController::class)->whereNumber('payment')->name('accounts');
    Route::get('{payment}/edit', [RequestMutationController::class, 'edit'])->whereNumber('payment')->name('edit');
    Route::put('{payment}', [RequestMutationController::class, 'update'])->whereNumber('payment')->name('update');
    Route::delete('{payment}', [RequestMutationController::class, 'destroy'])->whereNumber('payment')->name('destroy');
});

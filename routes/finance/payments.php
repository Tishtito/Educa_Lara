<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Finance\FeePaymentController;
use App\Http\Controllers\Api\Finance\FeeRefundController;
use App\Http\Controllers\Api\Finance\StudentAccountController;
use Illuminate\Support\Facades\Route;

/*
| Finance: payments. Required by routes/api.php inside auth, tenant, password.changed,
| subscribed and module:finance, under the /finance prefix.
*/

Route::get('payments', [FeePaymentController::class, 'index'])->middleware('can:view_finance');
Route::post('payments', [FeePaymentController::class, 'store'])->middleware('can:record_fee_payments');
Route::post('payments/import', [FeePaymentController::class, 'import'])->middleware(['can:record_fee_payments', 'throttle:20,1,fee-payments-import']);
Route::get('payments/{payment}', [FeePaymentController::class, 'show'])->whereNumber('payment')->middleware('can:view_finance');
Route::get('payments/{payment}/pdf', [FeePaymentController::class, 'pdf'])->whereNumber('payment')->middleware('can:view_finance');
Route::post('payments/{payment}/splits', [FeePaymentController::class, 'identify'])->whereNumber('payment')->middleware('can:record_fee_payments');
Route::post('payments/{payment}/reversal', [FeePaymentController::class, 'reversal'])->whereNumber('payment')->middleware('can:record_fee_payments');
Route::put('splits/{split}/allocations', [FeePaymentController::class, 'allocate'])->whereNumber('split')->middleware('can:record_fee_payments');

Route::get('students/{student}/account', StudentAccountController::class)->whereNumber('student')->middleware('can:view_finance');

Route::get('refunds', [FeeRefundController::class, 'index'])->middleware('can:view_finance');
Route::post('refunds', [FeeRefundController::class, 'store'])->middleware('can:record_fee_payments');

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Finance\FinanceSettingsController;
use App\Http\Controllers\Api\Finance\NoticesController;
use App\Http\Controllers\Api\Finance\ReportsController;
use App\Http\Controllers\Api\Finance\StatementsController;
use Illuminate\Support\Facades\Route;

/*
| Finance: reports. Required by routes/api.php inside auth, tenant, password.changed,
| subscribed and module:finance, under the /finance prefix.
*/

Route::middleware('can:view_finance')->group(function (): void {
    Route::get('overview', [ReportsController::class, 'overview']);
    Route::get('arrears', [ReportsController::class, 'arrears']);
    Route::get('revenue', [ReportsController::class, 'revenue']);

    Route::get('students/{student}/statement', [StatementsController::class, 'student'])->whereNumber('student');
    Route::get('students/{student}/statement/pdf', [StatementsController::class, 'studentPdf'])->whereNumber('student');
    Route::get('guardians/{guardian}/statement', [StatementsController::class, 'guardian'])->whereNumber('guardian');
    Route::get('guardians/{guardian}/statement/pdf', [StatementsController::class, 'guardianPdf'])->whereNumber('guardian');

    Route::get('notices/preview', [NoticesController::class, 'preview']);
    Route::get('settings', [FinanceSettingsController::class, 'show']);
});

Route::post('notices', [NoticesController::class, 'store'])->middleware(['can:issue_fee_invoices', 'throttle:20,1,fee-notices']);
Route::put('settings', [FinanceSettingsController::class, 'update'])->middleware('can:manage_fee_setup');

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Finance\FeeAwardController;
use App\Http\Controllers\Api\Finance\FeeDocumentController;
use App\Http\Controllers\Api\Finance\FeeInvoiceRunController;
use App\Http\Controllers\Api\Finance\FeePrintBatchController;
use App\Http\Controllers\Api\Finance\FeeSchemeController;
use App\Http\Controllers\Api\Finance\FeeSponsorController;
use Illuminate\Support\Facades\Route;

/*
| Finance: billing. Required by routes/api.php inside auth, tenant, password.changed,
| subscribed and module:finance, under the /finance prefix.
*/

Route::middleware('can:view_finance')->group(function (): void {
    Route::get('schemes', [FeeSchemeController::class, 'index']);
    Route::get('sponsors', [FeeSponsorController::class, 'index']);
    Route::get('sponsors/{sponsor}', [FeeSponsorController::class, 'show'])->whereNumber('sponsor');
    Route::get('awards', [FeeAwardController::class, 'index']);

    Route::get('invoice-runs', [FeeInvoiceRunController::class, 'index']);
    Route::get('invoice-runs/{run}', [FeeInvoiceRunController::class, 'show'])->whereNumber('run');
    Route::get('invoice-runs/{run}/families', [FeeInvoiceRunController::class, 'families'])->whereNumber('run');
    Route::get('documents', [FeeDocumentController::class, 'index']);
    Route::get('documents/{document}', [FeeDocumentController::class, 'show'])->whereNumber('document');
    Route::get('documents/{document}/pdf', [FeeDocumentController::class, 'print'])->whereNumber('document');
    Route::get('guardians/{guardian}/invoice/pdf', [FeeDocumentController::class, 'guardianInvoice'])->whereNumber('guardian');

    // Batches of invoices also need issue_fee_invoices: the controller asks, as it depends on the kind.
    Route::post('print-batches', [FeePrintBatchController::class, 'store']);
    Route::get('print-batches/{batch}', [FeePrintBatchController::class, 'show'])->whereNumber('batch');
    Route::get('print-batches/{batch}/download', [FeePrintBatchController::class, 'download'])->whereNumber('batch');
});

Route::middleware('can:manage_fee_awards')->group(function (): void {
    Route::post('schemes', [FeeSchemeController::class, 'store']);
    Route::post('schemes/starter', [FeeSchemeController::class, 'starter']);
    Route::patch('schemes/{scheme}', [FeeSchemeController::class, 'update'])->whereNumber('scheme');
    Route::delete('schemes/{scheme}', [FeeSchemeController::class, 'destroy'])->whereNumber('scheme');
    Route::post('sponsors', [FeeSponsorController::class, 'store']);
    Route::patch('sponsors/{sponsor}', [FeeSponsorController::class, 'update'])->whereNumber('sponsor');
    Route::delete('sponsors/{sponsor}', [FeeSponsorController::class, 'destroy'])->whereNumber('sponsor');
    Route::post('awards', [FeeAwardController::class, 'store']);
    Route::post('awards/{award}/end', [FeeAwardController::class, 'end'])->whereNumber('award');
});

Route::middleware('can:issue_fee_invoices')->group(function (): void {
    Route::post('invoice-runs/preview', [FeeInvoiceRunController::class, 'preview']);
    Route::post('invoice-runs/adjust', [FeeInvoiceRunController::class, 'adjust']);
    Route::post('invoice-runs', [FeeInvoiceRunController::class, 'store']);
    Route::post('invoice-runs/{run}/email', [FeeInvoiceRunController::class, 'email'])->whereNumber('run');
    Route::post('documents/{document}/email', [FeeDocumentController::class, 'email'])->whereNumber('document');
    Route::post('notes', [FeeDocumentController::class, 'storeNote']);
    Route::post('opening-balances/import', [FeeDocumentController::class, 'importOpeningBalances']);
});

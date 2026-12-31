<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Finance\ApprovalController;
use App\Http\Controllers\Api\Finance\FeeCategoryController;
use App\Http\Controllers\Api\Finance\FeeProfileController;
use App\Http\Controllers\Api\Finance\FeeStructureController;
use App\Http\Controllers\Api\Finance\GuardianController;
use App\Http\Controllers\Api\Finance\OptionalItemController;
use App\Http\Controllers\Api\Finance\StudentCategoryController;
use Illuminate\Support\Facades\Route;

// Set-up: fee types, pupil categories and profiles, guardians, structures and
// approvals (docs/finance.md). Loaded by routes/api.php under /finance.

Route::middleware('can:view_finance')->group(function (): void {
    Route::get('fee-categories', [FeeCategoryController::class, 'index']);
    Route::get('student-categories', [StudentCategoryController::class, 'index']);
    Route::get('profiles', [FeeProfileController::class, 'index']);
    Route::get('optional-items', [OptionalItemController::class, 'index']);
    Route::get('guardians', [GuardianController::class, 'index']);
    Route::get('guardians/{guardian}', [GuardianController::class, 'show'])->whereNumber('guardian');
    Route::get('structures', [FeeStructureController::class, 'index']);
    Route::get('structures/{structure}', [FeeStructureController::class, 'show'])->whereNumber('structure');
    Route::get('approvals', [ApprovalController::class, 'index']);
});

Route::middleware('can:manage_fee_setup')->group(function (): void {
    Route::post('fee-categories', [FeeCategoryController::class, 'store']);
    Route::post('fee-categories/starter', [FeeCategoryController::class, 'starter']);
    Route::patch('fee-categories/{feeCategory}', [FeeCategoryController::class, 'update'])->whereNumber('feeCategory');
    Route::delete('fee-categories/{feeCategory}', [FeeCategoryController::class, 'destroy'])->whereNumber('feeCategory');

    Route::post('student-categories', [StudentCategoryController::class, 'store']);
    Route::patch('student-categories/{studentCategory}', [StudentCategoryController::class, 'update'])->whereNumber('studentCategory');
    Route::delete('student-categories/{studentCategory}', [StudentCategoryController::class, 'destroy'])->whereNumber('studentCategory');

    Route::put('profiles', [FeeProfileController::class, 'update']);
    Route::put('optional-items/{itemKey}', [OptionalItemController::class, 'update'])->whereUuid('itemKey');

    Route::post('guardians', [GuardianController::class, 'store']);
    Route::post('guardians/sync', [GuardianController::class, 'sync']);
    Route::patch('guardians/{guardian}', [GuardianController::class, 'update'])->whereNumber('guardian');
    Route::post('guardians/{guardian}/students', [GuardianController::class, 'addStudent'])->whereNumber('guardian');
    Route::delete('guardians/{guardian}/students/{student}', [GuardianController::class, 'removeStudent'])->whereNumber(['guardian', 'student']);
    Route::post('guardians/{guardian}/merge', [GuardianController::class, 'merge'])->whereNumber('guardian');
    Route::post('guardians/{guardian}/keep', [GuardianController::class, 'keep'])->whereNumber('guardian');
});

Route::middleware('can:manage_fee_structures')->group(function (): void {
    Route::post('structures', [FeeStructureController::class, 'store']);
    Route::put('structures/{structure}', [FeeStructureController::class, 'update'])->whereNumber('structure');
    Route::delete('structures/{structure}', [FeeStructureController::class, 'destroy'])->whereNumber('structure');
    Route::post('structures/{structure}/submit', [FeeStructureController::class, 'submit'])->whereNumber('structure');
    Route::post('structures/{structure}/new-version', [FeeStructureController::class, 'newVersion'])->whereNumber('structure');
    Route::post('structures/{structure}/copy', [FeeStructureController::class, 'copy'])->whereNumber('structure');
});

// Nobody approves what they may not see.
Route::middleware(['can:approve_finance', 'can:view_finance'])->group(function (): void {
    Route::post('approvals/{approval}/approve', [ApprovalController::class, 'approve'])->whereNumber('approval');
    Route::post('approvals/{approval}/reject', [ApprovalController::class, 'reject'])->whereNumber('approval');
});

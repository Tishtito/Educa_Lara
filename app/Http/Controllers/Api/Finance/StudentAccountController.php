<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Ledger\LineBalance;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\Finance\Payments\PaymentPresenter;
use App\Domain\People\Models\Student;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** GET /finance/students/{student}/account: any pupil, also one who has left owing money. */
class StudentAccountController extends Controller
{
    public function __invoke(Student $student, StudentAccounts $accounts, LineBalances $balances): JsonResponse
    {
        $guardian = GuardianLink::query()->where('student_id', $student->id)->where('is_primary', true)->with('guardian')->first()?->guardian;
        $held = array_filter($accounts->depositsHeld($student->id));

        return response()->json(['success' => true, 'data' => [
            'student' => PaymentPresenter::student($student->load(['enrolments.schoolClass', 'enrolments.academicYear'])),
            'guardian' => $guardian ? ['id' => $guardian->id, 'name' => $guardian->name, 'phone' => $guardian->phone, 'email' => $guardian->email] : null,
            'summary' => array_map(Money::json(...), $accounts->summary($student->id)),
            'open_lines' => $balances->forStudents([$student->id])
                ->filter(fn (LineBalance $b) => $b->outstanding() > 0)
                ->map(fn (LineBalance $b) => [
                    'line_id' => $b->line->id,
                    'document_number' => $b->line->document->number,
                    'category_name' => $b->line->category?->name,
                    'description' => $b->line->description,
                    'due_on' => $b->line->due_on?->toDateString(),
                    'amount' => Money::json($b->charged),
                    'outstanding' => Money::json($b->outstanding()),
                ])->values()->all(),
            'deposits' => FeeCategory::query()->whereKey(array_keys($held))->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (FeeCategory $c) => ['fee_category_id' => $c->id, 'name' => $c->name, 'held' => Money::json($held[$c->id])])->all(),
            'pending_refunds' => FeeRefund::query()->where('student_id', $student->id)->where('status', ApprovalStatus::Pending)->orderBy('id')->get()
                ->map(fn (FeeRefund $r) => ['id' => $r->id, 'source' => $r->source->value, 'fee_category_id' => $r->fee_category_id, 'amount' => Money::json(Money::cents($r->amount))])->all(),
        ]]);
    }
}

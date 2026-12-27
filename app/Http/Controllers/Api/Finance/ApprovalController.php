<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Setup\StudentBriefs;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Everything waiting for a second look, and what was decided. */
class ApprovalController extends Controller
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly StudentBriefs $briefs,
    ) {}

    /** GET /finance/approvals?status=pending&type=&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::enum(ApprovalStatus::class)],
            'type' => ['nullable', Rule::enum(ApprovalSubject::class)],
        ]);

        $page = FeeApproval::query()
            ->when($request->string('status')->toString(), fn ($q, string $status) => $q->where('status', $status))
            ->when($request->string('type')->toString(), fn ($q, string $type) => $q->where('subject_type', $type))
            ->with(['requester', 'decider'])
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page') ?: 50, 1), 200));

        return response()->json([
            'success' => true,
            'data' => $this->present($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** POST /finance/approvals/{approval}/approve */
    public function approve(Request $request, FeeApproval $approval): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->one($this->approvals->approve($approval, $request->user(), $data['note'] ?? null));
    }

    /** POST /finance/approvals/{approval}/reject */
    public function reject(Request $request, FeeApproval $approval): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Say why it is rejected.']);

        return $this->one($this->approvals->reject($approval, $request->user(), $data['note']));
    }

    private function one(FeeApproval $approval): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->present(collect([$approval->load(['requester', 'decider'])]))[0]]);
    }

    /**
     * @param  Collection<int, FeeApproval>  $approvals
     * @return list<array<string, mixed>>
     */
    private function present(Collection $approvals): array
    {
        $students = $this->briefs->for($approvals->pluck('student_id'));

        return $approvals->map(fn (FeeApproval $a) => [
            'id' => $a->id,
            'type' => $a->subject_type->value,
            'subject_id' => $a->subject_id,
            'title' => $a->title,
            'amount' => $a->amount === null ? null : Money::json(Money::cents($a->amount)),
            'reason' => $a->reason,
            'status' => $a->status->value,
            'student' => $students[$a->student_id ?? 0] ?? null,
            'requested_by' => $a->requester?->name,
            'requested_at' => $a->created_at?->toIso8601String(),
            'decided_by' => $a->decider?->name,
            'decided_at' => $a->decided_at?->toIso8601String(),
            'decision_note' => $a->decision_note,
        ])->values()->all();
    }
}

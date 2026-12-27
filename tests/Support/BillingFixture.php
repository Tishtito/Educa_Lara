<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Academics\Models\Grade;
use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\FeeStructureTarget;
use App\Domain\People\Models\Student;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Structures and requests for the billing tests. Used with FinanceFixture. */
trait BillingFixture
{
    /** A request leaves no tenant behind; these tests read the tables after most of them. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->actingForSchool($this->school);

        return $response;
    }

    /**
     * An approved structure for term 1.
     *
     * @param  list<array<string, mixed>>  $items  category and amount, and any other column
     */
    protected function structure(SchoolClass|Grade $target, array $items, ?FeeStructure $previous = null): FeeStructure
    {
        $previous?->update(['status' => StructureStatus::Superseded]);
        $structure = FeeStructure::query()->create([
            'school_id' => $this->school->id, 'academic_year_id' => $this->year->id, 'name' => 'Fees '.uniqid(), 'status' => StructureStatus::Approved, 'previous_id' => $previous?->id,
        ]);
        FeeStructureTarget::query()->create(['school_id' => $this->school->id, 'fee_structure_id' => $structure->id]
            + ($target instanceof Grade ? ['grade_id' => $target->id] : ['class_id' => $target->id]));

        foreach ($items as $i => $item) {
            /** @var FeeCategory $category */
            $category = $item['category'];
            unset($item['category']);
            FeeStructureItem::query()->create($item + [
                'school_id' => $this->school->id, 'fee_structure_id' => $structure->id, 'item_key' => (string) Str::uuid(), 'fee_category_id' => $category->id,
                'term_id' => $this->terms[1]->id, 'due_on' => '2026-01-31', 'sort_order' => $i,
            ]);
        }

        return $structure->load(['items' => fn ($q) => $q->orderBy('sort_order')]);
    }

    protected function invoiceRun(array $extra = [], string $path = ''): TestResponse
    {
        return $this->as($this->admin)->postJson("/api/finance/invoice-runs{$path}", $extra + ['academic_year_id' => $this->year->id, 'term_id' => $this->terms[1]->id]);
    }

    protected function preview(array $extra = []): array
    {
        return $this->invoiceRun($extra, '/preview')->assertOk()->json('data');
    }

    /** Approves everything that waits, oldest first. */
    protected function approveAll(): void
    {
        foreach (FeeApproval::query()->where('status', 'pending')->orderBy('id')->get() as $approval) {
            app(ApprovalService::class)->approve($approval, $this->admin);
        }
    }

    /** @return array<string, int|float> shillings */
    protected function account(Student $student): array
    {
        return array_map(fn (int $c) => $c / 100, app(StudentAccounts::class)->summary($student->id));
    }
}

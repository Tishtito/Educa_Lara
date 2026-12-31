<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Models\FeePrintBatch;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateFeePrintBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Many documents as one PDF, made on the reports queue. */
class FeePrintBatchController extends Controller
{
    use BillingResponses;

    public function __construct(private readonly TenantManager $tenancy) {}

    public function store(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(GenerateFeePrintBatch::SOURCES))]])['kind'];

        // The route asks for view_finance; only invoices need more.
        if (in_array($kind, ['invoices', 'family_invoices'], true) && ! $request->user()->can('issue_fee_invoices')) {
            return response()->json(['success' => false, 'message' => 'You may not print invoices in bulk.'], 403);
        }

        $batch = FeePrintBatch::query()->create([
            'school_id' => $this->tenancy->currentOrFail()->id,
            'kind' => $kind,
            'params' => $request->validate($this->rules($kind))['params'],
            'status' => RunStatus::Queued,
            'requested_by' => $request->user()->id,
        ]);
        GenerateFeePrintBatch::dispatch($batch->id);

        return $this->ok($this->present($batch->fresh()), 202);
    }

    public function show(FeePrintBatch $batch): JsonResponse
    {
        return $this->ok($this->present($batch));
    }

    public function download(FeePrintBatch $batch): Response
    {
        if ($batch->status !== RunStatus::Completed || $batch->storage_path === null || ! Storage::disk('local')->exists($batch->storage_path)) {
            return response()->json(['success' => false, 'message' => 'This PDF is not ready, or has expired. Print it again.'], 409);
        }

        return Storage::disk('local')->download($batch->storage_path, "{$batch->kind}-{$batch->created_at->format('Y-m-d')}.pdf", [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function rules(string $kind): array
    {
        $owned = fn (string $table) => Rule::exists($table, 'id')->where('school_id', $this->tenancy->currentOrFail()->id);

        return ['params' => ['required', 'array']] + match ($kind) {
            'invoices' => [
                'params.term_id' => ['required', 'integer', $owned('terms')],
                'params.class_id' => ['nullable', 'integer', $owned('classes')],
            ],
            'family_invoices' => ['params.run_id' => ['required', 'integer', $owned('fee_invoice_runs')]],
            'statements' => [
                'params.academic_year_id' => ['required', 'integer', $owned('academic_years')],
                'params.term_id' => ['nullable', 'integer', $owned('terms')],
                'params.class_id' => ['required', 'integer', $owned('classes')],
            ],
            'notices' => [
                'params.guardian_ids' => ['required', 'array', 'min:1', 'max:200'],
                'params.guardian_ids.*' => ['integer', 'distinct', $owned('guardians')],
            ],
        };
    }

    private function present(FeePrintBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'kind' => $batch->kind,
            'status' => $batch->status->value,
            'documents_count' => $batch->documents_count,
            'error' => $batch->error,
        ];
    }
}

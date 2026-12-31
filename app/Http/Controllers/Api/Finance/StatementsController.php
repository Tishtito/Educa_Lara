<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Printing\StatementPrint;
use App\Domain\Finance\Reports\StatementService;
use App\Domain\People\Models\Student;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ReportFilterRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Statements of account for a pupil or a guardian's family. Without a year or term: the current year. */
class StatementsController extends Controller
{
    public function __construct(
        private readonly StatementService $statements,
        private readonly StatementPrint $print,
    ) {}

    public function student(ReportFilterRequest $request, Student $student): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->statements->forStudent($student->id, $this->period($request))]);
    }

    public function studentPdf(ReportFilterRequest $request, Student $student): Response
    {
        return $this->pdf($this->print->student($student->id, $this->period($request)), $student->full_name);
    }

    public function guardian(ReportFilterRequest $request, Guardian $guardian): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->statements->forGuardian($guardian, $this->period($request))]);
    }

    public function guardianPdf(ReportFilterRequest $request, Guardian $guardian): Response
    {
        return $this->pdf($this->print->guardian($guardian, $this->period($request)), $guardian->name);
    }

    private function period(ReportFilterRequest $request): array
    {
        return $this->statements->period($request->id('academic_year_id'), $request->id('term_id'));
    }

    private function pdf(string $pdf, string $name): Response
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Str::slug("fee statement {$name}").'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

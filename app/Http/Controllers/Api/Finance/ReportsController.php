<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Reports\FeeReports;
use App\Domain\Finance\Repositories\ArrearsRepository;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ReportFilterRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** GET /api/finance/overview, /arrears and /revenue (docs/finance.md). */
class ReportsController extends Controller
{
    public function __construct(private readonly FeeReports $reports) {}

    public function overview(ReportFilterRequest $request): JsonResponse
    {
        return $this->data($this->reports->overview($request->id('academic_year_id'), $request->id('term_id')));
    }

    public function arrears(ReportFilterRequest $request): JsonResponse
    {
        $request->validate([
            'group_by' => ['nullable', Rule::in(ArrearsRepository::GROUPS)],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->data($this->reports->arrears(
            $request->input('group_by') ?? 'student',
            $request->input('as_of') ?? SchoolDate::today(),
            array_combine(ReportFilterRequest::FILTERS, array_map($request->id(...), ReportFilterRequest::FILTERS)),
        ));
    }

    /** Without dates: this academic year so far. */
    public function revenue(ReportFilterRequest $request): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);

        $to = $request->input('to') ?? SchoolDate::today();
        $from = $request->input('from')
            ?? AcademicYear::query()->where('is_current', true)->where('starts_on', '<=', $to)->first()?->starts_on?->toDateString()
            ?? substr($to, 0, 4).'-01-01';

        if ($from > $to) {
            throw ValidationException::withMessages(['to' => ['The end date must not be before the start date.']]);
        }

        return $this->data($this->reports->revenue($from, $to));
    }

    private function data(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data]);
    }
}

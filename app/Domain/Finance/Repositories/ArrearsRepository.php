<?php

declare(strict_types=1);

namespace App\Domain\Finance\Repositories;

use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Ledger\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What families owed at the end of any day, by age. The report-side twin of
 * Ledger\LineBalances: the same definition of "outstanding", but for a whole
 * school in one query and for past dates. FeeArrearsTest holds the two equal.
 *
 * A row counts on day D when from <= D and it was not undone by then
 * (reversed_on null or > D), so a report for a past date is never changed by
 * what happens later. Sponsored amounts are the sponsor's debt and are taken off.
 */
class ArrearsRepository
{
    public const BUCKETS = ['not_due', 'd0_30', 'd31_60', 'd61_90', 'd91_180', 'd180_plus'];

    public const GROUPS = ['student', 'guardian', 'class', 'grade', 'stream', 'year', 'term', 'category', 'age'];

    public function __construct(private readonly int $schoolId) {}

    /**
     * One row per group; amounts are DECIMAL strings.
     *
     * @param  array{academic_year_id?: ?int, term_id?: ?int, class_id?: ?int, fee_category_id?: ?int}  $filters
     * @return Collection<int, object>
     */
    public function grouped(string $groupBy, string $asOf, array $filters = []): Collection
    {
        $query = $this->aged($asOf, $filters);

        // Labels are MAX()ed: they depend on the key alone, but ONLY_FULL_GROUP_BY cannot always see it.
        match ($groupBy) {
            'student' => $query
                ->join('students as st', fn (JoinClause $j) => $j->on('st.id', '=', 'b.student_id')->where('st.school_id', $this->schoolId))
                ->leftJoinSub($this->primaryLinks(), 'gl', 'gl.student_id', '=', 'b.student_id')
                ->leftJoin('guardians as g', fn (JoinClause $j) => $j->on('g.id', '=', 'gl.guardian_id')->where('g.school_id', $this->schoolId))
                ->leftJoin('classes as c', fn (JoinClause $j) => $j->on('c.id', '=', 'b.class_id')->where('c.school_id', $this->schoolId))
                ->groupBy('b.student_id')
                ->selectRaw("b.student_id as group_key, MAX(st.full_name) as label, CONCAT_WS(' · ', MAX(st.assessment_no), MAX(c.name)) as detail, MAX(g.phone) as phone")
                ->orderByDesc('overdue')->orderByDesc('outstanding')->orderBy('label'),
            'guardian' => $query
                ->leftJoinSub($this->primaryLinks(), 'gl', 'gl.student_id', '=', 'b.student_id')
                ->leftJoin('guardians as g', fn (JoinClause $j) => $j->on('g.id', '=', 'gl.guardian_id')->where('g.school_id', $this->schoolId))
                ->groupBy('g.id')
                ->selectRaw('g.id as group_key, MAX(g.name) as label, NULL as detail, MAX(g.phone) as phone')
                ->orderByDesc('overdue')->orderByDesc('outstanding')->orderBy('label'),
            'class' => $query
                ->leftJoin('classes as c', fn (JoinClause $j) => $j->on('c.id', '=', 'b.class_id')->where('c.school_id', $this->schoolId))
                ->leftJoin('grades as gr', 'gr.id', '=', 'c.grade_id')   // platform-wide, no school_id
                ->groupBy('c.id')
                ->selectRaw('c.id as group_key, MAX(c.name) as label, NULL as detail')
                ->orderByRaw('c.id IS NULL, MAX(gr.ordinal), MAX(c.name)'),
            'grade' => $query
                ->leftJoin('classes as c', fn (JoinClause $j) => $j->on('c.id', '=', 'b.class_id')->where('c.school_id', $this->schoolId))
                ->leftJoin('grades as gr', 'gr.id', '=', 'c.grade_id')
                ->groupBy('gr.id')
                ->selectRaw('gr.id as group_key, MAX(gr.name) as label, NULL as detail')
                ->orderByRaw('gr.id IS NULL, MAX(gr.ordinal)'),
            // "Blue" across every grade.
            'stream' => $query
                ->leftJoin('classes as c', fn (JoinClause $j) => $j->on('c.id', '=', 'b.class_id')->where('c.school_id', $this->schoolId))
                ->leftJoin('streams as sm', fn (JoinClause $j) => $j->on('sm.id', '=', 'c.stream_id')->where('sm.school_id', $this->schoolId))
                ->groupBy('sm.id')
                ->selectRaw('sm.id as group_key, MAX(sm.name) as label, NULL as detail')
                ->orderByRaw('sm.id IS NULL, MAX(sm.sort_order), MAX(sm.name)'),
            'year' => $query
                ->leftJoin('academic_years as y', fn (JoinClause $j) => $j->on('y.id', '=', 'b.academic_year_id')->where('y.school_id', $this->schoolId))
                ->groupBy('y.id')
                ->selectRaw('y.id as group_key, MAX(y.name) as label, NULL as detail')
                ->orderByRaw('MAX(y.starts_on), MAX(y.name)'),
            'term' => $query
                ->leftJoin('terms as t', fn (JoinClause $j) => $j->on('t.id', '=', 'b.term_id')->where('t.school_id', $this->schoolId))
                ->leftJoin('academic_years as y', fn (JoinClause $j) => $j->on('y.id', '=', 't.academic_year_id')->where('y.school_id', $this->schoolId))
                ->groupBy('t.id')
                ->selectRaw('t.id as group_key, MAX(t.name) as label, MAX(y.name) as detail')
                ->orderByRaw('t.id IS NOT NULL, MAX(y.starts_on), MAX(y.name), MAX(t.term_number)'),
            'category' => $query
                ->leftJoin('fee_categories as fc', fn (JoinClause $j) => $j->on('fc.id', '=', 'b.fee_category_id')->where('fc.school_id', $this->schoolId))
                ->groupBy('fc.id')
                ->selectRaw('fc.id as group_key, MAX(fc.name) as label, NULL as detail')
                ->orderByRaw('fc.id IS NOT NULL, MAX(fc.sort_order), MAX(fc.name)'),
            'age' => $query->groupBy('b.bucket')->selectRaw('b.bucket as group_key, NULL as label, NULL as detail'),
        };

        return $query->get();
    }

    /** The whole of it, in the same columns as grouped(). */
    public function totals(string $asOf, array $filters = []): object
    {
        return $this->aged($asOf, $filters)->first();
    }

    /**
     * Each pupil's account at the end of $asOf, in cents. Only pupils with
     * something outstanding or prepaid. oldest_due is their oldest overdue date;
     * upcoming_due the latest unpaid due date from $asOf to $upcomingTo.
     *
     * @param  list<int>|null  $studentIds  null: the whole school
     * @return array<int, array{outstanding: int, overdue: int, prepaid: int, oldest_due: ?string, upcoming_due: ?string}>
     */
    public function accounts(string $asOf, ?array $studentIds = null, ?string $upcomingTo = null): array
    {
        $accounts = [];
        $empty = ['outstanding' => 0, 'overdue' => 0, 'prepaid' => 0, 'oldest_due' => null, 'upcoming_due' => null];

        $rows = DB::query()->fromSub($this->openLines($asOf, [], $studentIds), 'b')
            ->groupBy('b.student_id')
            ->selectRaw('b.student_id, SUM(b.net) as outstanding, SUM(CASE WHEN b.due_on < ? THEN b.net ELSE 0 END) as overdue', [$asOf])
            ->selectRaw('MIN(CASE WHEN b.due_on < ? THEN b.due_on END) as oldest_due', [$asOf])
            ->selectRaw('MAX(CASE WHEN b.due_on BETWEEN ? AND ? THEN b.due_on END) as upcoming_due', [$asOf, $upcomingTo ?? $asOf])
            ->get();

        foreach ($rows as $row) {
            $accounts[(int) $row->student_id] = [
                'outstanding' => Money::cents($row->outstanding), 'overdue' => Money::cents($row->overdue),
                'oldest_due' => $row->oldest_due, 'upcoming_due' => $row->upcoming_due,
            ] + $empty;
        }

        foreach ($this->prepaid($asOf, $studentIds) as $id => $cents) {
            $accounts[$id] = ['prepaid' => $cents] + ($accounts[$id] ?? $empty);
        }

        return $accounts;
    }

    /**
     * Pupils' money not yet put to any use, in cents.
     *
     * @param  list<int>|null  $studentIds
     * @return array<int, int> student id => cents, without zeros
     */
    public function prepaid(string $asOf, ?array $studentIds = null): array
    {
        $used = $this->standing(DB::table('fee_allocations as a')->where('a.school_id', $this->schoolId), 'a.allocated_on', 'a.reversed_on', $asOf)
            ->when($studentIds !== null, fn (Builder $q) => $q
                ->join('fee_payment_splits as us', 'us.id', '=', 'a.fee_payment_split_id')
                ->where('us.school_id', $this->schoolId)->whereIn('us.student_id', $studentIds))
            ->groupBy('a.fee_payment_split_id')
            ->selectRaw('a.fee_payment_split_id as split_id, SUM(a.amount) as total');

        return $this->standing(DB::table('fee_payment_splits as s')->where('s.school_id', $this->schoolId), 's.split_on', 's.reversed_on', $asOf)
            ->whereNotNull('s.student_id')
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('s.student_id', $studentIds))
            ->leftJoinSub($used, 'u', 'u.split_id', '=', 's.id')
            ->groupBy('s.student_id')
            ->selectRaw('s.student_id, SUM(s.amount - COALESCE(u.total, 0)) as free')
            ->pluck('free', 'student_id')
            ->map(fn ($free) => Money::cents((string) $free))
            ->filter()
            ->all();
    }

    /**
     * Who pupils are now: name, this year's class and the guardian who is billed.
     *
     * @param  list<int>|null  $studentIds  null: the whole school
     * @param  list<int>|null  $guardianIds  only these guardians' pupils
     * @return Collection<int, object> keyed by student id, in name order
     */
    public function pupils(?array $studentIds = null, ?array $guardianIds = null): Collection
    {
        return DB::table('students as st')
            ->where('st.school_id', $this->schoolId)
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('st.id', $studentIds))
            ->leftJoinSub($this->primaryLinks(), 'gl', 'gl.student_id', '=', 'st.id')
            ->when($guardianIds !== null, fn (Builder $q) => $q->whereIn('gl.guardian_id', $guardianIds))
            ->leftJoin('student_enrolments as e', fn (JoinClause $j) => $this->currentEnrolment($j, 'st.id'))
            ->leftJoin('classes as c', fn (JoinClause $j) => $j->on('c.id', '=', 'e.class_id')->where('c.school_id', $this->schoolId))
            ->orderBy('st.full_name')->orderBy('st.id')
            ->get(['st.id', 'st.full_name', 'st.assessment_no', 'c.id as class_id', 'c.name as class_name', 'gl.guardian_id'])
            ->keyBy('id');
    }

    /** openLines() with ages, and the sums every report shows. */
    private function aged(string $asOf, array $filters): Builder
    {
        $aged = DB::query()->fromSub($this->openLines($asOf, $filters), 'o')->select('o.*')->selectRaw(
            "CASE WHEN o.due_on IS NULL OR o.due_on >= ? THEN 'not_due'
                WHEN DATEDIFF(?, o.due_on) <= 30 THEN 'd0_30'
                WHEN DATEDIFF(?, o.due_on) <= 60 THEN 'd31_60'
                WHEN DATEDIFF(?, o.due_on) <= 90 THEN 'd61_90'
                WHEN DATEDIFF(?, o.due_on) <= 180 THEN 'd91_180'
                ELSE 'd180_plus' END as bucket",
            [$asOf, $asOf, $asOf, $asOf, $asOf],
        );

        $query = DB::query()->fromSub($aged, 'b')->selectRaw(
            "COUNT(DISTINCT b.student_id) as students, COALESCE(SUM(b.net), 0) as outstanding,
            COALESCE(SUM(CASE WHEN b.bucket <> 'not_due' THEN b.net ELSE 0 END), 0) as overdue"
        );

        foreach (self::BUCKETS as $bucket) {
            $query->selectRaw("COALESCE(SUM(CASE WHEN b.bucket = '{$bucket}' THEN b.net ELSE 0 END), 0) as {$bucket}");
        }

        return $query;
    }

    /**
     * Every charge not fully covered at the end of $asOf, with what was left of it.
     *
     * @param  list<int>|null  $studentIds
     */
    private function openLines(string $asOf, array $filters, ?array $studentIds = null): Builder
    {
        // The pupils are repeated inside each sum so that asking for one class
        // does not add up the whole school first.
        $credited = DB::table('fee_document_lines as cl')
            ->join('fee_documents as cd', 'cd.id', '=', 'cl.fee_document_id')
            ->where('cl.school_id', $this->schoolId)->where('cd.school_id', $this->schoolId)
            ->where('cd.status', DocumentStatus::Issued->value)->where('cd.type', DocumentType::CreditNote->value)
            ->where('cd.issued_on', '<=', $asOf)
            ->whereNotNull('cl.against_line_id')
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('cl.student_id', $studentIds))
            ->groupBy('cl.against_line_id')->selectRaw('cl.against_line_id as line_id, SUM(cl.amount) as total');

        $awarded = $this->standing(DB::table('fee_award_applications as ap')->where('ap.school_id', $this->schoolId), 'ap.applied_on', 'ap.reversed_on', $asOf)
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('ap.student_id', $studentIds))
            ->groupBy('ap.fee_document_line_id')->selectRaw('ap.fee_document_line_id as line_id, SUM(ap.amount) as total');

        $paid = $this->standing(DB::table('fee_allocations as a')->where('a.school_id', $this->schoolId), 'a.allocated_on', 'a.reversed_on', $asOf)
            ->whereNotNull('a.fee_document_line_id')
            ->when($studentIds !== null, fn (Builder $q) => $q
                ->join('fee_document_lines as al', 'al.id', '=', 'a.fee_document_line_id')
                ->where('al.school_id', $this->schoolId)->whereIn('al.student_id', $studentIds))
            ->groupBy('a.fee_document_line_id')->selectRaw('a.fee_document_line_id as line_id, SUM(a.amount) as total');

        $net = 'l.amount - COALESCE(cr.total, 0) - COALESCE(aw.total, 0) - COALESCE(pd.total, 0)';

        return DB::table('fee_document_lines as l')
            ->join('fee_documents as d', 'd.id', '=', 'l.fee_document_id')
            ->leftJoinSub($credited, 'cr', 'cr.line_id', '=', 'l.id')
            ->leftJoinSub($awarded, 'aw', 'aw.line_id', '=', 'l.id')
            ->leftJoinSub($paid, 'pd', 'pd.line_id', '=', 'l.id')
            ->leftJoin('student_enrolments as e', fn (JoinClause $j) => $this->currentEnrolment($j, 'l.student_id'))
            ->where('l.school_id', $this->schoolId)->where('d.school_id', $this->schoolId)
            ->where('d.status', DocumentStatus::Issued->value)->whereIn('d.type', DocumentType::charges())
            ->where('d.issued_on', '<=', $asOf)
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('l.student_id', $studentIds))
            ->when($filters['academic_year_id'] ?? null, fn (Builder $q, int $id) => $q->where('d.academic_year_id', $id))
            ->when($filters['term_id'] ?? null, fn (Builder $q, int $id) => $q->where('d.term_id', $id))
            ->when($filters['class_id'] ?? null, fn (Builder $q, int $id) => $q->where('e.class_id', $id))
            ->when($filters['fee_category_id'] ?? null, fn (Builder $q, int $id) => $q->where('l.fee_category_id', $id))
            ->whereRaw("{$net} <> 0")
            ->select(['l.id', 'l.student_id', 'l.fee_category_id', 'l.due_on', 'd.academic_year_id', 'd.term_id', 'e.class_id'])
            ->selectRaw("{$net} as net");
    }

    private function standing(Builder $query, string $from, string $until, string $asOf): Builder
    {
        return $query->where($from, '<=', $asOf)
            ->where(fn (Builder $q) => $q->whereNull($until)->orWhere($until, '>', $asOf));
    }

    /** One guardian per pupil whatever the links say: a second primary link must not count a debt twice. */
    private function primaryLinks(): Builder
    {
        return DB::table('guardian_student')
            ->where('school_id', $this->schoolId)->where('is_primary', true)
            ->groupBy('student_id')->selectRaw('student_id, MIN(guardian_id) as guardian_id');
    }

    private function currentEnrolment(JoinClause $join, string $student): void
    {
        $join->on('e.student_id', '=', $student)
            ->where('e.school_id', $this->schoolId)
            ->where('e.academic_year_id', $this->currentYearId());
    }

    private ?int $currentYear = null;

    /** 0 when no year is current: everybody is then without a class, and nothing is counted twice. */
    private function currentYearId(): int
    {
        return $this->currentYear ??= (int) DB::table('academic_years')
            ->where('school_id', $this->schoolId)->where('is_current', true)
            ->orderByDesc('starts_on')->orderByDesc('id')->value('id');
    }
}

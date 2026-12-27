<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Enums\Residence;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\StudentFeeProfile;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\People\Models\StudentEnrolment;
use Illuminate\Support\Collection;

/**
 * Works out what pupils should be charged for a term. The preview, the real run
 * and the differences all ask here, so what is previewed is what is issued.
 * Reads only; anything it cannot decide is a problem for the school, not a guess.
 */
class FeeAssessor
{
    /**
     * Pupils actively enrolled in the term's year, by class and name.
     *
     * @param  array{grade_ids?: list<int>, class_ids?: list<int>}  $scope  a pupil in any of them; both empty: the whole school
     * @param  list<int>|null  $studentIds
     * @return Collection<int, StudentEnrolment>
     */
    public function pupils(Term $term, array $scope = [], ?array $studentIds = null): Collection
    {
        $grades = $scope['grade_ids'] ?? [];
        $classes = $scope['class_ids'] ?? [];

        return StudentEnrolment::query()
            ->where('academic_year_id', $term->academic_year_id)
            ->where('status', 'active')
            ->whereHas('student')
            ->when($studentIds !== null, fn ($q) => $q->whereIn('student_id', $studentIds))
            ->when($grades !== [] || $classes !== [], fn ($q) => $q->where(fn ($q) => $q
                ->whereIn('class_id', $classes)
                ->orWhereHas('schoolClass', fn ($q) => $q->whereIn('grade_id', $grades))))
            ->with(['student', 'schoolClass' => fn ($q) => $q->withTrashed()])
            ->get()
            ->sortBy(fn (StudentEnrolment $e) => [$e->schoolClass?->name, $e->student->full_name, $e->student_id])
            ->values();
    }

    /**
     * @param  Collection<int, StudentEnrolment>  $enrolments
     * @return array<int, PupilAssessment> keyed by student id, in the order given
     */
    public function assess(Term $term, Collection $enrolments): array
    {
        $studentIds = $enrolments->pluck('student_id')->all();
        [$byClass, $byGrade] = $this->structures($term);

        $profiles = StudentFeeProfile::query()->where('academic_year_id', $term->academic_year_id)
            ->whereIn('student_id', $studentIds)->get()->keyBy('student_id');
        $taken = [];
        foreach (StudentOptionalFee::query()->whereIn('student_id', $studentIds)->get(['student_id', 'item_key']) as $row) {
            $taken[$row->student_id][$row->item_key] = true;
        }

        $assessments = [];
        foreach ($enrolments as $enrolment) {
            // A structure for the class itself beats the one for its grade.
            $found = $byClass[$enrolment->class_id] ?? $byGrade[$enrolment->schoolClass?->grade_id] ?? [];

            $assessments[$enrolment->student_id] = match (count($found)) {
                0 => new PupilAssessment($enrolment, null, [], 'No approved fee structure for this class.'),
                1 => $this->charge($enrolment, $found[0], $profiles->get($enrolment->student_id), $taken[$enrolment->student_id] ?? []),
                default => new PupilAssessment($enrolment, null, [], 'More than one approved fee structure covers this class: '
                    .implode(', ', array_map(fn (FeeStructure $s) => $s->name, $found)).'.'),
            };
        }

        return $assessments;
    }

    /** @param  array<string, true>  $taken  item_keys of the optional items the pupil takes */
    private function charge(StudentEnrolment $enrolment, FeeStructure $structure, ?StudentFeeProfile $profile, array $taken): PupilAssessment
    {
        // No profile row means a day pupil with no category.
        $residence = $profile?->residence ?? Residence::Day;
        $category = $profile?->fee_student_category_id;

        $items = $structure->items->filter(fn (FeeStructureItem $i) => ($i->residence === null || $i->residence === $residence)
            && ($i->fee_student_category_id === null || $i->fee_student_category_id === $category)
            && (! $i->is_optional || isset($taken[$i->item_key]))
            && Money::cents($i->amount) > 0)->values()->all();

        return new PupilAssessment($enrolment, $structure->id, $items, $items === [] ? 'Nothing to charge this pupil in this term.' : null);
    }

    /** @return array{0: array<int, list<FeeStructure>>, 1: array<int, list<FeeStructure>>} by class id, by grade id */
    private function structures(Term $term): array
    {
        $byClass = [];
        $byGrade = [];

        $structures = FeeStructure::query()
            ->where('academic_year_id', $term->academic_year_id)
            ->where('status', StructureStatus::Approved)
            ->with(['targets', 'items' => fn ($q) => $q->where('term_id', $term->id), 'items.category'])
            ->orderBy('id')->get();

        foreach ($structures as $structure) {
            $structure->setRelation('items', $structure->items
                ->sortBy(fn (FeeStructureItem $i) => [$i->due_on->toDateString(), $i->category?->sort_order ?? 0, $i->sort_order, $i->id])->values());

            foreach ($structure->targets as $target) {
                if ($target->class_id !== null) {
                    $byClass[$target->class_id][] = $structure;
                } elseif ($target->grade_id !== null) {
                    $byGrade[$target->grade_id][] = $structure;
                }
            }
        }

        return [$byClass, $byGrade];
    }
}

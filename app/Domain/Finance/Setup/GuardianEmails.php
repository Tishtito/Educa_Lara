<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Billing\Mpesa\Phone;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Student;
use Illuminate\Support\Collection;

/**
 * Keeps the guardian email typed on pupils and the one in Finance the same.
 * The latest edit wins, wherever it was made, clearing included. Without an
 * edit only blanks are filled: which of two different addresses is right is
 * not ours to decide.
 *
 * Only between records of the same person (see guardianOf): an aunt linked by
 * hand must not get her address put beside the mother's name.
 *
 * Call it holding GuardianLock. Pupils are written with a query, not saved, so
 * StudentGuardianObserver does not start another sync.
 */
class GuardianEmails
{
    /**
     * The email was edited on this pupil.
     *
     * @param  list<int>  $exceptStudents  pupils whose own edit is still to be carried over
     */
    public function fromPupil(int $studentId, array $exceptStudents = []): void
    {
        // Read now: Finance may have changed it since the pupil was saved.
        $student = Student::query()->find($studentId);
        $guardian = $student === null ? null : $this->guardianOf($student, $this->links([$studentId])->get($studentId));

        if ($guardian === null) {
            return;
        }

        $guardian->fill(['email' => $student->guardian_email])->save();
        $this->toPupils($guardian, $exceptStudents);
    }

    /**
     * The email was edited on this guardian: every pupil who is theirs gets it.
     *
     * @param  list<int>  $exceptStudents
     */
    public function toPupils(Guardian $guardian, array $exceptStudents = []): void
    {
        $this->write($this->pupilsOf($guardian)->whereNotIn('id', $exceptStudents), $guardian->email);
    }

    public function fillBlanks(Guardian $guardian): void
    {
        $pupils = $this->pupilsOf($guardian);

        if ($guardian->email === null) {
            $email = $pupils->firstWhere('guardian_email', '!==', null)?->guardian_email;

            if ($email === null) {
                return;
            }

            $guardian->fill(['email' => $email])->save();
        }

        $this->write($pupils->whereNull('guardian_email'), $guardian->email);
    }

    /**
     * fillBlanks for the guardians of these pupils, reading everything at once
     * and touching only families where one side is blank.
     *
     * @param  list<int>  $studentIds
     */
    public function fillBlanksFor(array $studentIds): void
    {
        $links = $this->links($studentIds);

        Student::query()->whereKey($links->keys())->orderBy('id')->get()
            ->map(function (Student $student) use ($links): ?Guardian {
                $guardian = $this->guardianOf($student, $links->get($student->id));

                return $guardian !== null && ($guardian->email === null) !== ($student->guardian_email === null) ? $guardian : null;
            })
            ->filter()
            ->unique('id')
            ->each(fn (Guardian $guardian) => $this->fillBlanks($guardian));
    }

    /**
     * Which of a pupil's guardians is the one described on the pupil: the one
     * of that name, else the one read from the pupil, else the one with that
     * phone (renamed in Finance since). Null when it is nobody linked.
     *
     * @param  Collection<int, GuardianLink>|null  $links
     */
    private function guardianOf(Student $student, ?Collection $links): ?Guardian
    {
        $links = ($links ?? collect())->sortByDesc('is_primary');
        $name = GuardianDuplicates::nameKey($student->guardian_name);
        $phone = Phone::normalise($student->guardian_phone);

        $link = ($name === '' ? null : $links->first(fn (GuardianLink $l) => GuardianDuplicates::nameKey($l->guardian->name) === $name))
            ?? $links->firstWhere('source', GuardianSync::SYNCED)
            ?? ($phone === null ? null : $links->first(fn (GuardianLink $l) => $l->guardian->phone_norm === $phone));

        return $link?->guardian;
    }

    /** @return Collection<int, Student> the pupils on whom this guardian is the one described */
    private function pupilsOf(Guardian $guardian): Collection
    {
        $links = $this->links($guardian->links()->pluck('student_id')->all());

        return Student::query()->whereKey($links->keys())->orderBy('id')->get()
            ->filter(fn (Student $student) => $this->guardianOf($student, $links->get($student->id))?->id === $guardian->id);
    }

    /**
     * @param  list<int>  $studentIds
     * @return Collection<int, Collection<int, GuardianLink>> by pupil
     */
    private function links(array $studentIds): Collection
    {
        return GuardianLink::query()->with('guardian')->whereIn('student_id', $studentIds)->orderBy('id')->get()->groupBy('student_id');
    }

    /** @param  Collection<int, Student>  $pupils */
    private function write(Collection $pupils, ?string $email): void
    {
        $changed = $pupils->filter(fn (Student $student) => $student->guardian_email !== $email)->pluck('id');

        if ($changed->isNotEmpty()) {
            Student::query()->whereKey($changed)->update(['guardian_email' => $email]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Billing\Mpesa\Phone;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceEmail;
use App\Domain\Finance\Models\FeeNotice;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds guardians from the guardian name and phone typed on each pupil, so
 * brothers and sisters are billed together. Same phone and same name is one
 * person; anything less certain is kept apart. Pupils with a link made by a
 * person are left alone, and running it again changes nothing. Emails follow
 * the rules of GuardianEmails, for those pupils too.
 */
class GuardianSync
{
    public const SYNCED = 'synced';

    public const MANUAL = 'manual';

    private const CHUNK = 200;

    public function __construct(
        private readonly GuardianLock $lock,
        private readonly GuardianDuplicates $duplicates,
        private readonly GuardianEmails $emails,
    ) {}

    /**
     * @param  list<int>|null  $studentIds  null: every pupil of the current school
     * @param  list<int>  $emailEdited  those of them whose guardian email was just edited
     * @return array{created: int, linked: int, review: int} review: how many guardians now wait for a decision
     */
    public function run(?array $studentIds = null, array $emailEdited = []): array
    {
        $created = $linked = 0;

        Student::query()
            // Pupils named here may have just been blanked, email included.
            ->when($studentIds !== null, fn ($q) => $q->whereKey($studentIds), fn ($q) => $q
                ->where(fn ($q) => $q->whereNotNull('guardian_name')->orWhereNotNull('guardian_phone')))
            ->select(['id', 'school_id', 'full_name', 'guardian_name', 'guardian_phone', 'guardian_email'])
            ->chunkById(self::CHUNK, function (Collection $students) use ($emailEdited, &$created, &$linked): void {
                $this->lock->run(function () use ($students, $emailEdited, &$created, &$linked): void {
                    $links = GuardianLink::query()->with('guardian')->whereIn('student_id', $students->modelKeys())->get()->groupBy('student_id');

                    foreach ($students as $student) {
                        [$new, $moved] = $this->sync($student, $links->get($student->id) ?? collect(), in_array($student->id, $emailEdited, true));
                        $created += (int) $new;
                        $linked += (int) $moved;
                    }

                    // After every link is settled, so brothers and sisters are found.
                    foreach (array_intersect($students->modelKeys(), $emailEdited) as $id) {
                        // In id order, leaving alone those still to come: in one import the later row wins.
                        $this->emails->fromPupil($id, array_values(array_filter($emailEdited, fn (int $other) => $other > $id)));
                    }

                    $this->emails->fillBlanksFor($students->modelKeys());
                });
            });

        return ['created' => $created, 'linked' => $linked, 'review' => Guardian::query()->where('needs_review', true)->count()];
    }

    /**
     * @param  Collection<int, GuardianLink>  $links
     * @return array{0: bool, 1: bool} whether a guardian was created, and whether the pupil was linked
     */
    private function sync(Student $student, Collection $links, bool $emailEdited): array
    {
        if ($links->contains('source', self::MANUAL)) {
            return [false, false];
        }

        $name = Str::squish((string) $student->guardian_name);
        $phone = Str::squish((string) $student->guardian_phone);
        $norm = Phone::normalise($phone);
        $current = $links->first()?->guardian;

        // No name and no usable phone says nothing about who the guardian is.
        if ($name === '' && $norm === null) {
            return [false, false];
        }

        $sameName = $current !== null && ($name === '' || GuardianDuplicates::nameKey($current->name) === GuardianDuplicates::nameKey($name));

        if ($sameName && ($norm === null || $current->phone_norm === $norm)) {
            return [false, false];
        }

        $guardian = $name === '' ? null : $this->duplicates->same($name, $norm);

        // The same person with a new number, and nobody else depends on the old
        // one: correct it, so their invoices and payments stay with them.
        if ($guardian === null && $sameName && $name !== '' && $current->links()->count() === 1) {
            $old = $current->phone_norm;
            $current->fill(['phone' => $phone, 'phone_norm' => $norm, 'needs_review' => false])->save();
            $this->duplicates->settle($old);
            $this->duplicates->flag($norm);

            return [false, false];
        }

        $isNew = $guardian === null;
        $guardian ??= Guardian::query()->create([
            'school_id' => $student->school_id,
            // A number with no name still reaches somebody. Named after the
            // pupil, so two such pupils are flagged rather than assumed a family.
            'name' => $name !== '' ? $name : mb_substr("Parent of {$student->full_name}", 0, 160),
            'phone' => $phone !== '' ? $phone : null,
            'phone_norm' => $norm,
        ]);

        GuardianLink::query()->whereKey($links->pluck('id'))->delete();
        GuardianLink::query()->create([
            'school_id' => $student->school_id,
            'guardian_id' => $guardian->id,
            'student_id' => $student->id,
            'is_primary' => true,
            'source' => self::SYNCED,
        ]);

        if ($current !== null) {
            $this->removeIfUnused($current, $student, $emailEdited);
        }

        if ($isNew) {
            $this->duplicates->flag($norm);
        }

        return [$isNew, true];
    }

    /**
     * A corrected spelling would otherwise leave the misspelt guardian behind.
     * Anything recorded about them keeps them, but not an email the pupil still
     * has, nor one just replaced on the pupil ($emailEdited).
     */
    private function removeIfUnused(Guardian $guardian, Student $student, bool $emailEdited): void
    {
        $used = ($guardian->email !== null && ! $emailEdited && $guardian->email !== $student->guardian_email)
            || $guardian->links()->exists()
            || FeeDocument::query()->where('guardian_id', $guardian->id)->exists()
            || FeePayment::query()->where('guardian_id', $guardian->id)->exists()
            || FeeNotice::query()->where('guardian_id', $guardian->id)->exists()
            || FeeInvoiceEmail::query()->where('guardian_id', $guardian->id)->exists();

        if (! $used) {
            $guardian->delete();
            $this->duplicates->settle($guardian->phone_norm);
        }
    }
}

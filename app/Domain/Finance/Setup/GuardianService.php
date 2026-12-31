<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Billing\Mpesa\Phone;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceEmail;
use App\Domain\Finance\Models\FeeNotice;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Student;
use Illuminate\Validation\ValidationException;

/**
 * Guardians as people keep them. Whatever a person decides is marked manual, so
 * GuardianSync never undoes it. Each pupil with guardians has exactly one
 * primary: the one billed.
 */
class GuardianService
{
    public function __construct(
        private readonly GuardianLock $lock,
        private readonly GuardianDuplicates $duplicates,
        private readonly GuardianEmails $emails,
    ) {}

    /** @param  array{name: string, phone?: ?string, email?: ?string}  $data */
    public function create(int $schoolId, array $data): Guardian
    {
        return $this->lock->run(function () use ($schoolId, $data): Guardian {
            $norm = Phone::normalise($data['phone'] ?? null);
            $this->refuseSame($data['name'], $norm, null, 'Add the pupil to them instead.');

            $guardian = Guardian::query()->create($data + ['school_id' => $schoolId, 'phone_norm' => $norm]);
            $this->duplicates->flag($norm);

            return $guardian->refresh();
        });
    }

    /** @param  array{name?: string, phone?: ?string, email?: ?string}  $data */
    public function update(Guardian $guardian, array $data): Guardian
    {
        return $this->lock->run(function () use ($guardian, $data): Guardian {
            $guardian = Guardian::query()->findOrFail($guardian->id);
            [$oldKey, $oldNorm] = [GuardianDuplicates::nameKey($guardian->name), $guardian->phone_norm];
            $guardian->fill($data);
            $guardian->phone_norm = Phone::normalise($guardian->phone);

            $renamed = GuardianDuplicates::nameKey($guardian->name) !== $oldKey;
            $moved = $guardian->phone_norm !== $oldNorm;
            $emailEdited = $guardian->isDirty('email');

            if ($renamed || $moved) {
                $this->refuseSame($guardian->name, $guardian->phone_norm, $guardian->id, 'Merge the two instead.');
                // The pupils' own details no longer lead here, so the sync would
                // create the old guardian again.
                $guardian->links()->update(['source' => GuardianSync::MANUAL]);
            }

            if ($moved) {
                $guardian->needs_review = false;
            }
            $guardian->save();

            if ($moved) {
                $this->duplicates->settle($oldNorm);
                $this->duplicates->flag($guardian->phone_norm);
            }

            if ($emailEdited) {
                $this->emails->toPupils($guardian);
            }

            return $guardian->refresh();
        });
    }

    public function link(Guardian $guardian, Student $student, ?string $relationship, ?bool $primary): void
    {
        $this->lock->run(function () use ($guardian, $student, $relationship, $primary): void {
            $link = GuardianLink::query()->firstOrNew(['guardian_id' => $guardian->id, 'student_id' => $student->id]);
            $others = GuardianLink::query()->where('student_id', $student->id)->where('guardian_id', '!=', $guardian->id);
            $otherPrimary = (clone $others)->where('is_primary', true)->exists();

            // Somebody must be billed, so the only guardian is the primary one whatever was asked.
            $isPrimary = ! $otherPrimary || ($primary ?? ($link->exists && $link->is_primary));

            if ($isPrimary) {
                $others->update(['is_primary' => false]);
            }

            $link->fill([
                'school_id' => $student->school_id,
                'relationship' => $relationship ?? $link->relationship,
                'is_primary' => $isPrimary,
                'source' => GuardianSync::MANUAL,
            ])->save();

            $this->emails->fillBlanks($guardian->refresh());
        });
    }

    public function unlink(Guardian $guardian, Student $student): void
    {
        $this->lock->run(function () use ($guardian, $student): void {
            GuardianLink::query()->where('guardian_id', $guardian->id)->where('student_id', $student->id)->firstOrFail()->delete();
            $this->ensurePrimary($student->id);
        });
    }

    /** $from and $into are one person: everything of $from's moves to $into, and $from goes. */
    public function merge(Guardian $from, Guardian $into): Guardian
    {
        if ($from->id === $into->id) {
            throw ValidationException::withMessages(['into_id' => 'Choose a different guardian to merge into.']);
        }

        return $this->lock->run(function () use ($from, $into): Guardian {
            // Read again under the lock: somebody may have merged either of them meanwhile.
            $from = Guardian::query()->lockForUpdate()->findOrFail($from->id);
            $into = Guardian::query()->lockForUpdate()->findOrFail($into->id);
            $already = $into->links()->get()->keyBy('student_id');

            foreach ($from->links()->get() as $link) {
                $kept = $already->get($link->student_id);

                if ($kept === null) {
                    // Manual, or the next sync would read the old name and undo the merge.
                    $link->fill(['guardian_id' => $into->id, 'source' => GuardianSync::MANUAL])->save();

                    continue;
                }

                $link->delete();
                $kept->fill([
                    'is_primary' => $kept->is_primary || $link->is_primary,
                    'relationship' => $kept->relationship ?? $link->relationship,
                    'source' => GuardianSync::MANUAL,
                ])->save();
            }

            // Who the money belongs to, not what was issued: the documents'
            // own guardian_name stays as it was printed.
            FeeDocument::query()->where('guardian_id', $from->id)->update(['guardian_id' => $into->id]);
            FeePayment::query()->where('guardian_id', $from->id)->update(['guardian_id' => $into->id]);
            // Notices cascade with the guardian; losing them would remind the family twice.
            FeeNotice::query()->where('guardian_id', $from->id)->update(['guardian_id' => $into->id]);
            FeeInvoiceEmail::query()->where('guardian_id', $from->id)->update(['guardian_id' => $into->id]);

            $into->email ??= $from->email;
            $gainsPhone = $into->phone === null && $from->phone !== null;
            if ($gainsPhone) {
                $into->fill(['phone' => $from->phone, 'phone_norm' => $from->phone_norm, 'needs_review' => $from->needs_review]);
            }
            $into->save();

            $from->delete();
            $this->duplicates->settle($from->phone_norm);

            // The person merging chose whose details stay.
            if ($into->email !== null) {
                $this->emails->toPupils($into);
            }

            return $into->refresh();
        });
    }

    /** Not a duplicate of anybody who shares the phone. */
    public function keep(Guardian $guardian): Guardian
    {
        return $this->lock->run(function () use ($guardian): Guardian {
            $guardian = Guardian::query()->findOrFail($guardian->id);
            $guardian->fill(['needs_review' => false])->save();
            $this->duplicates->settle($guardian->phone_norm);

            return $guardian;
        });
    }

    private function refuseSame(string $name, ?string $norm, ?int $exceptId, string $instead): void
    {
        $same = $this->duplicates->same($name, $norm, $exceptId);

        if ($same !== null) {
            throw new FinanceRuleViolation("{$same->name} is already a guardian with that phone number. {$instead}");
        }
    }

    private function ensurePrimary(int $studentId): void
    {
        $links = GuardianLink::query()->where('student_id', $studentId)->orderBy('id')->get();

        if ($links->isNotEmpty() && ! $links->contains('is_primary', true)) {
            $links->first()->fill(['is_primary' => true])->save();
        }
    }
}

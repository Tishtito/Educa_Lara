<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\People\Models\Student;
use App\Jobs\SyncGuardians;
use Illuminate\Support\Facades\DB;

/**
 * Keeps guardians in step with the name, phone and email typed on a pupil. Covers the
 * pupil form, the spreadsheet import and the legacy importer alike.
 *
 * Changed pupils are collected and handed to one job after the commit, so
 * importing 2,000 pupils asks once whether the school has the module, and
 * queues one job. Schools without it pay only that one question.
 */
class StudentGuardianObserver
{
    /** @var array<int, array<int, bool>> school id => pupil id => whether the email was edited. Static: Eloquent makes a new observer per event. */
    private static array $changed = [];

    public function saved(Student $student): void
    {
        // wasRecentlyCreated stays true when the same instance is saved again;
        // only an update leaves changes behind.
        $created = $student->wasRecentlyCreated && $student->getChanges() === [];
        $relevant = $created
            ? filled($student->guardian_name) || filled($student->guardian_phone)
            : $student->wasChanged(['guardian_name', 'guardian_phone', 'guardian_email']);

        if (! $relevant) {
            return;
        }

        $schoolId = (int) $student->school_id;
        $studentId = (int) $student->id;
        // A new pupil without an email says nothing about it; one cleared later does.
        $emailEdited = $created ? filled($student->guardian_email) : $student->wasChanged('guardian_email');
        self::$changed[$schoolId][$studentId] = $emailEdited || (self::$changed[$schoolId][$studentId] ?? false);

        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(static function () use ($schoolId, $studentId): void {
                unset(self::$changed[$schoolId][$studentId]);
            });
        }

        DB::afterCommit(static function () use ($schoolId): void {
            $changed = self::$changed[$schoolId] ?? [];
            unset(self::$changed[$schoolId]);

            if ($changed !== [] && app(SchoolModules::class)->enabled($schoolId, Modules::FINANCE)) {
                SyncGuardians::dispatch($schoolId, array_keys($changed), array_keys(array_filter($changed)));
            }
        });
    }
}

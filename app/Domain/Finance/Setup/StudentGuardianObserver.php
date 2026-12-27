<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\People\Models\Student;
use App\Jobs\SyncGuardians;
use Illuminate\Support\Facades\DB;

/**
 * Keeps guardians in step with the name and phone typed on a pupil. Covers the
 * pupil form, the spreadsheet import and the legacy importer alike.
 *
 * Changed pupils are collected and handed to one job after the commit, so
 * importing 2,000 pupils asks once whether the school has the module, and
 * queues one job. Schools without it pay only that one question.
 */
class StudentGuardianObserver
{
    /** @var array<int, array<int, true>> school id => pupil ids. Static: Eloquent makes a new observer per event. */
    private static array $changed = [];

    public function saved(Student $student): void
    {
        $relevant = $student->wasRecentlyCreated
            ? filled($student->guardian_name) || filled($student->guardian_phone)
            : $student->wasChanged(['guardian_name', 'guardian_phone']);

        if (! $relevant) {
            return;
        }

        $schoolId = (int) $student->school_id;
        $studentId = (int) $student->id;
        self::$changed[$schoolId][$studentId] = true;

        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(static function () use ($schoolId, $studentId): void {
                unset(self::$changed[$schoolId][$studentId]);
            });
        }

        DB::afterCommit(static function () use ($schoolId): void {
            $ids = array_keys(self::$changed[$schoolId] ?? []);
            unset(self::$changed[$schoolId]);

            if ($ids !== [] && app(SchoolModules::class)->enabled($schoolId, Modules::FINANCE)) {
                SyncGuardians::dispatch($schoolId, $ids);
            }
        });
    }
}

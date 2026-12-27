<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Billing\Subscriptions;
use App\Domain\Finance\Reports\BalanceNotices;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Emails parents about fees due soon or overdue, for schools that turned
 * reminders on (finance settings). Scheduled daily; running it again the same
 * day sends nothing more. fee_notices is the record of who was told and when.
 */
class SendFeeReminders extends Command
{
    protected $signature = 'fees:remind';

    protected $description = 'Email fee balance reminders to parents';

    public function handle(TenantManager $tenancy, SchoolModules $modules, Subscriptions $subscriptions, BalanceNotices $notices): int
    {
        $sent = 0;
        $failed = false;

        foreach (School::query()->where('status', '<>', 'suspended')->orderBy('id')->get() as $school) {
            if (! $modules->enabled($school, Modules::FINANCE) || ! $subscriptions->isActive($school)) {
                continue;
            }

            try {
                $sent += $tenancy->asSchool($school, fn () => $notices->remind());
            } catch (Throwable $e) {
                // One school's trouble must not keep the others' parents waiting.
                report($e);
                $this->error("School {$school->id}: {$e->getMessage()}");
                $failed = true;
            }
        }

        $this->info("Sent {$sent} fee reminders.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

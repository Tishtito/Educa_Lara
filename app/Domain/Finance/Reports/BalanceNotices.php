<?php

declare(strict_types=1);

namespace App\Domain\Finance\Reports;

use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeNotice;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Tenancy\TenantManager;
use App\Notifications\Finance\BalanceNotice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Tells families what they owe: by hand from the notices screen, and by itself from fees:remind. */
class BalanceNotices
{
    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly FamilyBalances $balances,
        private readonly FinanceSettings $settings,
    ) {}

    /** @return list<array<string, mixed>> families who owe, for choosing from */
    public function preview(?int $classId, int $minCents, bool $overdueOnly): array
    {
        $families = array_filter($this->owing(), fn (array $f) => $f['balance'] >= $minCents
            && (! $overdueOnly || $f['overdue'] > 0)
            && ($classId === null || in_array($classId, array_column($f['students'], 'class_id'), true)));
        $last = $this->lastSent(array_keys($families));

        return array_values(array_map(fn (int $id, array $f) => [
            'guardian_id' => $id,
            'name' => $f['guardian']->name,
            'phone' => $f['guardian']->phone,
            'email' => $f['guardian']->email,
            'students' => array_map(fn (array $s) => [
                'id' => $s['id'], 'full_name' => $s['full_name'], 'assessment_no' => $s['assessment_no'], 'class_name' => $s['class_name'],
                'balance' => Money::json($s['balance']),
            ], $f['students']),
            'balance' => Money::json($f['balance']),
            'overdue' => Money::json($f['overdue']),
            'last_sent_on' => $last[$id] ?? null,
        ], array_keys($families), $families));
    }

    /**
     * Emails these guardians. Those who owe nothing by now are passed over.
     *
     * @param  list<int>  $guardianIds
     * @return array{sent: int, no_email: int}
     */
    public function send(array $guardianIds, ?string $message, ?int $userId): array
    {
        $result = ['sent' => 0, 'no_email' => 0];

        foreach ($this->owing($guardianIds) as $family) {
            $result[$this->deliver($family, $message, $userId, false) ? 'sent' : 'no_email']++;
        }

        return $result;
    }

    /** The day's automatic reminders. Safe to run again: a family already told today is passed over. */
    public function remind(): int
    {
        $reminders = $this->settings->get()['reminders'];
        if (! $reminders['enabled']) {
            return 0;
        }

        $today = SchoolDate::today();
        $families = $this->owing(null, Carbon::parse($today)->addDays($reminders['days_before'])->toDateString());
        $last = $this->lastSent(array_keys($families));
        $sent = 0;

        foreach ($families as $id => $family) {
            $since = $this->reminderDay($family, $today, $reminders);

            if ($since !== null && ($last[$id] ?? '') < $since && $this->deliver($family, null, null, true)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * The latest day a reminder fell due for this family, today or before: they
     * get one now unless a notice went out since. Looking back rather than only
     * at today means a day the server was down is caught up. While anything is
     * overdue the oldest debt sets the rhythm, so several due dates do not turn
     * into several rhythms.
     */
    private function reminderDay(array $family, string $today, array $reminders): ?string
    {
        $days = [];

        if ($family['upcoming_due'] !== null) {
            $days[] = Carbon::parse($family['upcoming_due'])->subDays($reminders['days_before'])->toDateString();
        }
        if ($family['oldest_due'] !== null) {
            $overdue = (int) Carbon::parse($family['oldest_due'])->diffInDays(Carbon::parse($today));
            $times = intdiv($overdue, $reminders['every_days_after']);
            if ($times > 0) {
                $days[] = Carbon::parse($family['oldest_due'])->addDays($times * $reminders['every_days_after'])->toDateString();
            }
        }

        return $days === [] ? null : max($days);
    }

    /** Whether it was sent; false without a usable address (or, automatically, when one went out today). */
    private function deliver(array $family, ?string $message, ?int $userId, bool $automatic): bool
    {
        $guardian = $family['guardian'];

        if (! filter_var((string) $guardian->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $today = SchoolDate::today();

        return DB::transaction(function () use ($guardian, $family, $message, $userId, $automatic, $today): bool {
            // Locked, so two runs at the same moment cannot both find nothing sent.
            Guardian::query()->whereKey($guardian->id)->lockForUpdate()->first();

            if ($automatic && FeeNotice::query()->where('guardian_id', $guardian->id)->where('as_of', $today)->exists()) {
                return false;
            }

            FeeNotice::query()->create([
                'school_id' => $guardian->school_id, 'guardian_id' => $guardian->id, 'channel' => 'email',
                'balance' => Money::decimal($family['balance']), 'as_of' => $today, 'is_automatic' => $automatic, 'sent_by' => $userId,
            ]);

            // To the address, not the Guardian: the worker has no tenant, so
            // fetching the model again there would find nobody.
            Notification::route('mail', $guardian->email)->notify(new BalanceNotice(
                schoolId: $guardian->school_id,
                guardianName: $guardian->name,
                pupils: array_values(array_map(
                    fn (array $s) => ['name' => $s['full_name'], 'class' => $s['class_name'], 'balance' => $s['balance']],
                    array_filter($family['students'], fn (array $s) => $s['balance'] !== 0),
                )),
                balance: $family['balance'],
                overdue: $family['overdue'],
                asOf: $today,
                paymentInstructions: $this->settings->get()['payment_instructions'],
                note: $message,
            ));

            return true;
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function owing(?array $guardianIds = null, ?string $upcomingTo = null): array
    {
        return array_filter($this->balances->families($guardianIds, $upcomingTo), fn (array $f) => $f['balance'] > 0);
    }

    /** @return array<int, string> guardian id => date */
    private function lastSent(array $guardianIds): array
    {
        return FeeNotice::query()->whereIn('guardian_id', $guardianIds)->groupBy('guardian_id')
            ->selectRaw('guardian_id, MAX(as_of) as last_on')->pluck('last_on', 'guardian_id')
            ->map(fn ($date) => substr((string) $date, 0, 10))->all();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Billing\Models\SchoolSubscription;
use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Models\FeeNotice;
use App\Domain\Finance\Printing\NoticePrint;
use App\Domain\Finance\Reports\FinanceSettings;
use App\Domain\Messaging\Models\EmailLog;
use App\Domain\Tenancy\Models\SchoolSetting;
use App\Notifications\Finance\BalanceNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FinanceFixture;
use Tests\Support\FinanceReportScenario;
use Tests\TestCase;

/** Balance notices, reminders and the settings behind them. */
class FeeNoticesTest extends TestCase
{
    use FinanceFixture;
    use FinanceReportScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function remindersOn(int $before = 3, int $every = 7): void
    {
        app(FinanceSettings::class)->save(['payment_instructions' => null, 'reminders' => ['enabled' => true, 'days_before' => $before, 'every_days_after' => $every]]);
        SchoolSubscription::query()->update(['paid_until' => '2027-12-31']);
    }

    /** @return int how many went out that morning */
    private function remindOn(string $date): int
    {
        $this->travelTo("{$date} 04:00:00");   // 07:00 in Nairobi
        $before = FeeNotice::query()->count();
        $this->forgetTenant();
        $this->artisan('fees:remind')->assertSuccessful();
        $this->actingForSchool($this->school);

        return FeeNotice::query()->count() - $before;
    }

    public function test_preview_lists_families_who_owe(): void
    {
        $owing = $this->guardian('Asha Test', email: 'asha@example.test');
        $amani = $this->pupil('Amani', guardian: $owing);
        $baraka = $this->pupil('Baraka', $this->makeClass('Grade A Green'), $owing);
        $this->charge($amani, [[$this->tuition, 1000, '2026-01-31'], [$this->tuition, 500, '2026-04-30']]);
        $this->pay(300, [[$baraka, 300]]);
        $ahead = $this->guardian('Paid Ahead');
        $this->pay(50, [[$this->pupil('Chege', guardian: $ahead), 50]]);
        $later = $this->guardian('Due Later');
        $this->charge($this->pupil('Dalia', guardian: $later), [[$this->tuition, 200, '2026-04-30']]);

        $preview = function (string $query = ''): array {
            $data = $this->as($this->admin)->getJson("/api/finance/notices/preview?{$query}")->assertOk()->json('data');
            $this->actingForSchool($this->school);

            return $data;
        };

        $rows = $preview();
        $this->assertSame([$owing->id, $later->id], array_column($rows, 'guardian_id'));
        $this->assertEquals([1200, 1000, null], [$rows[0]['balance'], $rows[0]['overdue'], $rows[0]['last_sent_on']]);
        $this->assertEquals([['Amani Test', 1500], ['Baraka Test', -300]], array_map(fn ($s) => [$s['full_name'], $s['balance']], $rows[0]['students']));
        $this->assertSame([$owing->id], array_column($preview('overdue_only=1'), 'guardian_id'));
        $this->assertSame([$owing->id], array_column($preview('min_balance=200.50'), 'guardian_id'));
        $this->assertSame([$owing->id], array_column($preview('class_id='.$baraka->enrolmentFor($this->year->id)->class_id), 'guardian_id'));
    }

    public function test_sending_emails_only_families_who_owe_and_records_it(): void
    {
        Notification::fake();
        $owing = $this->guardian('Asha Test', email: 'asha@example.test');
        $this->charge($this->pupil('Amani', guardian: $owing), [[$this->tuition, 1000, '2026-01-31']]);
        $noEmail = $this->guardian('No Email');
        $this->charge($this->pupil('Baraka', guardian: $noEmail), [[$this->tuition, 1000, '2026-01-31']]);
        $clear = $this->guardian('Owes Nothing', email: 'clear@example.test');
        $this->pupil('Chege', guardian: $clear);

        $this->as($this->staffWith('view_finance'))->postJson('/api/finance/notices', ['guardian_ids' => [$owing->id]])->assertForbidden();
        $this->as($this->admin)->postJson('/api/finance/notices', ['guardian_ids' => [$owing->id, $noEmail->id, $clear->id], 'message' => 'Please pay.'])
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['sent' => 1, 'no_email' => 1]]);

        Notification::assertSentOnDemand(BalanceNotice::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'asha@example.test' && $n->balance === 100000);
        Notification::assertCount(1);

        $this->actingForSchool($this->school);
        $notice = FeeNotice::query()->sole();
        $this->assertSame([$owing->id, '1000.00', '2026-03-15', false, $this->admin->id], [$notice->guardian_id, $notice->balance, $notice->as_of->toDateString(), $notice->is_automatic, $notice->sent_by]);
        $this->assertSame('2026-03-15', $this->as($this->admin)->getJson('/api/finance/notices/preview')->json('data.0.last_sent_on'));
    }

    public function test_a_queued_notice_is_sent_by_a_worker_that_has_no_school(): void
    {
        config(['elimupass.queue.long_connection' => 'database']);
        $this->school->update(['email' => 'office@hilltop.test']);
        app(FinanceSettings::class)->save(['payment_instructions' => "Paybill 123456\nAccount: <b>pupil's number</b>", 'reminders' => []]);
        $guardian = $this->guardian('Asha *Test*', email: 'asha@example.test');
        $this->charge($this->pupil('Amani', guardian: $guardian), [[$this->tuition, 1000, '2026-01-31'], [$this->tuition, 250, '2026-04-30']]);

        $this->as($this->admin)->postJson('/api/finance/notices', ['guardian_ids' => [$guardian->id], 'message' => '[Pay here](https://evil.test) <script>x</script>'])->assertOk();

        $job = DB::table('jobs')->sole();
        $this->assertSame('notifications', $job->queue);
        $this->assertStringNotContainsString('Amani', $job->payload, 'Names of children are encrypted on the queue.');

        $this->forgetTenant();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true]);
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);

        $mail = iterator_to_array(app('mailer')->getSymfonyTransport()->messages())[0]->getOriginalMessage();
        $this->assertSame(['asha@example.test', 'Hilltop via Elimu Pass', 'office@hilltop.test'], [$mail->getTo()[0]->getAddress(), $mail->getFrom()[0]->getName(), $mail->getReplyTo()[0]->getAddress()]);
        $this->assertSame('Hilltop: fee balance of KES 1,250', $mail->getSubject());

        [$html, $text] = [(string) $mail->getHtmlBody(), (string) $mail->getTextBody()];
        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>pupil', $html);
        $this->assertStringContainsString('Asha *Test*', $html);
        $this->assertStringContainsString('KES 1,000 is overdue', $html);
        foreach (['Amani Test (Grade A Blue)', 'Paybill 123456', "Account: <b>pupil's number</b>", '[Pay here](https://evil.test)'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        $log = EmailLog::query()->sole();
        $this->assertSame(['fee_balance', $this->school->id, 'sent'], [$log->type, $log->school_id, $log->status]);
    }

    public function test_reminders_go_before_the_due_date_and_then_every_few_days(): void
    {
        Notification::fake();
        $this->remindersOn();
        $guardian = $this->guardian(email: 'parent@example.test');
        $student = $this->pupil(guardian: $guardian);
        $this->charge($student, [[$this->tuition, 1000, '2026-03-20']]);

        $sent = [];
        foreach (['03-16', '03-17', '03-17', '03-18', '03-20', '03-21', '03-26', '03-27', '03-27', '03-28', '04-02', '04-05', '04-06', '04-10'] as $day) {
            $sent[] = $this->remindOn("2026-{$day}");
        }
        // 3 days before; 7 days after; the 14th day (3 Apr) was missed and caught up on the 5th; then the 21st.
        $this->assertSame([0, 1, 0, 0, 0, 0, 0, 1, 0, 0, 0, 1, 0, 1], $sent);
        $this->assertTrue(FeeNotice::query()->get()->every(fn (FeeNotice $n) => $n->is_automatic && $n->sent_by === null));

        $this->pay(1000, [[$student, 1000]], '2026-04-11');
        app(LedgerAllocator::class)->settle($student->id);
        $this->assertSame(0, $this->remindOn('2026-04-17'));
    }

    public function test_reminders_are_only_for_schools_that_want_and_may_have_them(): void
    {
        Notification::fake();
        $this->charge($this->pupil(guardian: $this->guardian(email: 'parent@example.test')), [[$this->tuition, 1000, '2026-01-31']]);

        $this->assertSame(0, $this->remindOn('2026-03-16'), 'Off by default.');
        $this->remindersOn();

        $this->school->update(['status' => 'suspended']);
        $this->assertSame(0, $this->remindOn('2026-03-16'));
        $this->school->update(['status' => 'active']);

        SchoolSubscription::query()->update(['paid_until' => '2026-03-15']);
        $this->assertSame(0, $this->remindOn('2026-03-16'));
        SchoolSubscription::query()->update(['paid_until' => '2027-12-31']);

        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');
        $this->assertSame(0, $this->remindOn('2026-03-16'));
        app(SchoolModules::class)->set($this->school, Modules::FINANCE, true, null, null, 'Test');

        $this->assertSame(1, $this->remindOn('2026-03-16'));
    }

    public function test_settings(): void
    {
        $default = ['payment_instructions' => null, 'reminders' => ['enabled' => false, 'days_before' => 3, 'every_days_after' => 7]];
        $this->as($this->staffWith('view_finance'))->getJson('/api/finance/settings')->assertOk()->assertExactJson(['success' => true, 'data' => $default]);
        $this->as($this->staffWith('view_finance'))->putJson('/api/finance/settings', $default)->assertForbidden();

        $new = ['payment_instructions' => 'Paybill 123456', 'reminders' => ['enabled' => true, 'days_before' => 5, 'every_days_after' => 14]];
        $this->as($this->admin)->putJson('/api/finance/settings', $new)->assertOk()->assertExactJson(['success' => true, 'data' => $new]);
        $this->as($this->admin)->putJson('/api/finance/settings', ['reminders' => ['enabled' => true, 'days_before' => 5, 'every_days_after' => 0]] + $new)->assertUnprocessable();

        $other = $this->financeSchool('Riverside');
        $this->tenancy()->asSchool($other, fn () => $this->assertSame($default, app(FinanceSettings::class)->get()));
        $this->assertSame(1, SchoolSetting::query()->where('key', 'finance.settings')->count());

        $foreign = $this->guardian();
        $this->as($this->superadmin)->withHeader('X-School', $other->slug)->postJson('/api/finance/notices', ['guardian_ids' => [$foreign->id]])->assertUnprocessable();
    }

    public function test_printed_notices(): void
    {
        $guardian = $this->guardian('Asha <Test>');
        $this->charge($this->pupil(guardian: $guardian), [[$this->tuition, 1000, '2026-01-31']]);
        app(FinanceSettings::class)->save(['payment_instructions' => "Paybill 123456\nThen bring the slip", 'reminders' => []]);

        $result = app(NoticePrint::class)->render(['guardian_ids' => [$guardian->id, $this->guardian('Owes Nothing')->id]]);
        $this->assertSame(1, $result['count']);
        $this->assertStringStartsWith('%PDF', $result['pdf']);
    }
}

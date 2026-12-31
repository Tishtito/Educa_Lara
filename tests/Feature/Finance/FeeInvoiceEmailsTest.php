<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceEmail;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Finance\Models\FeePrintBatch;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\Finance\Setup\GuardianService;
use App\Domain\Messaging\Models\EmailLog;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\SchoolSetting;
use App\Jobs\IssueInvoices;
use App\Notifications\Finance\InvoiceEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Support\BillingFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Invoices emailed to guardians: with the run, after it, or one at a time. */
class FeeInvoiceEmailsTest extends TestCase
{
    use BillingFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1000]]);
    }

    /** @return list<Email> */
    private function mails(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage(), iterator_to_array(app('mailer')->getSymfonyTransport()->messages(), false));
    }

    /** @return list<string> */
    private function recipients(): array
    {
        return array_map(fn (Email $m) => $m->getTo()[0]->getAddress(), $this->mails());
    }

    private function onRealQueue(): void
    {
        config(['elimupass.queue.long_connection' => 'database']);
    }

    /** A run done by a worker, its emails left waiting on the queue. */
    private function runWithQueuedEmails(): int
    {
        $this->onRealQueue();
        $id = $this->invoiceRun(['email_guardians' => true])->assertStatus(202)->json('data.id');
        $this->work('reports');

        return $id;
    }

    /** As in production: a worker, with no school. */
    private function work(string $queue = 'notifications'): void
    {
        $this->forgetTenant();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true]);
        $this->actingForSchool($this->school);
    }

    private function emails(int $run): array
    {
        return $this->as($this->admin)->getJson("/api/finance/invoice-runs/{$run}")->assertOk()->json('data.emails');
    }

    private function emailRun(int $run): array
    {
        return $this->as($this->admin)->postJson("/api/finance/invoice-runs/{$run}/email")->assertStatus(202)->json('data');
    }

    public function test_nothing_is_emailed_unless_asked_and_then_once_a_family(): void
    {
        $asha = $this->guardian('Asha Test', email: 'asha@example.test');
        $paid = $this->guardian('Beka Test', '0712000002', 'beka@example.test');
        [$amani, , $dalila] = [$this->pupil('Amani', guardian: $asha), $this->pupil('Baraka', guardian: $asha), $this->pupil('Dalila', guardian: $paid)];
        $this->pay(1000, [[$dalila, 1000]]);

        $preview = $this->preview();
        $this->assertSame([2, 2], [$preview['families'], $preview['families_with_email']]);

        $this->invoiceRun(['class_ids' => [$this->makeClass('Grade A Green')->id]])->assertStatus(202);
        $run = $this->invoiceRun()->assertStatus(202)->assertJsonPath('data.invoices_count', 3)->json('data.id');
        $this->assertSame([], $this->mails());
        $this->assertSame([false, 2, 0, 2], array_values(array_intersect_key($this->emails($run), array_flip(['asked', 'families', 'sent', 'to_send']))));

        $this->pupil('Chege', guardian: $asha);
        $ticked = $this->invoiceRun(['email_guardians' => true])->assertStatus(202)->assertJsonPath('data.status', 'completed')->json('data.id');
        $this->assertSame(['asha@example.test'], $this->recipients(), 'Only the family invoiced by this run.');
        $this->assertSame([true, 1, 1, 0], array_values(array_intersect_key($this->emails($ticked), array_flip(['asked', 'families', 'sent', 'to_send']))));

        $mail = $this->mails()[0];
        $this->assertSame('Hilltop: invoice for Term 1, 2026', $mail->getSubject());
        foreach (['Amani Test (Grade A Blue): KES 1,000', 'Baraka Test', 'Chege Test', 'Total to pay: KES 3,000'] as $expected) {
            $this->assertStringContainsString($expected, str_replace('**', '', (string) $mail->getTextBody()));
        }
        $this->assertSame('invoice-term-1-2026.pdf', $mail->getAttachments()[0]->getFilename());
        $this->assertStringStartsWith('%PDF', $mail->getAttachments()[0]->getBody());

        // The first run, later: the family with nothing left to pay as well.
        $this->assertSame(['queued' => 2, 'no_email' => 0], $this->emailRun($run));
        $this->assertSame(['asha@example.test', 'asha@example.test', 'beka@example.test'], $this->recipients());
        $this->assertStringContainsString('nothing left to pay', (string) $this->mails()[2]->getTextBody());
        $this->assertSame(['queued' => 0, 'no_email' => 0], $this->emailRun($run));
        $this->assertCount(3, $this->mails());
        $this->assertSame(3, EmailLog::query()->where('type', 'fee_invoice')->where('status', 'sent')->count());
    }

    public function test_families_without_an_address_are_listed_printed_and_emailed_once_they_have_one(): void
    {
        Storage::fake('local');
        $none = $this->guardian('Asha Test');
        $bad = $this->guardian('Beka Test', '0712000002', 'not-an-address');
        $good = $this->guardian('Chao Test', '0712000003', 'chao@example.test');
        $this->pupil('Amani', guardian: $none);
        $this->pupil('Baraka', guardian: $bad);
        $this->pupil('Chege', guardian: $good);
        $alone = $this->pupil('Dalila');

        $preview = $this->preview();
        $this->assertSame([3, 1], [$preview['families'], $preview['families_with_email']]);
        $run = $this->invoiceRun(['email_guardians' => true])->assertStatus(202)->json('data.id');

        $families = $this->getJson("/api/finance/invoice-runs/{$run}/families")->assertOk()->json('data');
        $this->assertSame([['Asha Test', 'no_email'], ['Beka Test', 'no_email'], ['Chao Test', 'sent']], array_map(fn ($f) => [$f['name'], $f['status']], $families['families']));
        $this->assertSame([$alone->id], array_column($families['without_guardian'], 'id'));
        $this->assertSame('Amani Test', $families['families'][0]['students'][0]['full_name']);

        $batch = $this->postJson('/api/finance/print-batches', ['kind' => 'family_invoices', 'params' => ['run_id' => $run]])->assertStatus(202)
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.documents_count', 2)->json('data.id');
        $this->assertStringStartsWith('%PDF', $this->get("/api/finance/print-batches/{$batch}/download")->assertOk()->streamedContent());

        $none->update(['email' => 'asha@example.test']);
        $this->assertSame(['queued' => 1, 'no_email' => 1], $this->emailRun($run));
        $this->assertSame(['chao@example.test', 'asha@example.test'], $this->recipients());
    }

    public function test_the_worker_sends_the_right_schools_invoice_and_the_queue_holds_no_names(): void
    {
        $this->school->update(['email' => 'office@hilltop.test']);
        SchoolSetting::query()->create(['school_id' => $this->school->id, 'key' => 'finance.settings', 'value' => ['payment_instructions' => "Paybill 123456\n[Pay here](https://evil.test)"]]);
        $this->pupil('Amani', guardian: $this->guardian('Asha *Test*', email: 'asha@example.test'));
        $run = $this->runWithQueuedEmails();

        $job = DB::table('jobs')->sole();
        $this->assertSame('notifications', $job->queue);
        foreach (['Amani', 'asha@example.test'] as $private) {
            $this->assertStringNotContainsString($private, $job->payload);
        }
        $this->assertSame(1, $this->emails($run)['queued']);
        $this->assertSame(['queued' => 0, 'no_email' => 0], $this->emailRun($run));

        $this->work();
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        $mail = $this->mails()[0];
        $this->assertSame(['Hilltop via Elimu Pass', 'office@hilltop.test'], [$mail->getFrom()[0]->getName(), $mail->getReplyTo()[0]->getAddress()]);
        $this->assertStringNotContainsString('href="https://evil.test', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('Asha *Test*', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('Paybill 123456', (string) $mail->getTextBody());
        $this->assertSame(1, $this->emails($run)['sent']);
    }

    public function test_emails_are_spaced_and_a_retried_run_does_not_send_twice(): void
    {
        foreach (['Amani', 'Baraka', 'Chege'] as $i => $name) {
            $this->pupil($name, guardian: $this->guardian("Parent {$name}", "071200000{$i}", strtolower($name).'@example.test'));
        }
        $id = $this->runWithQueuedEmails();
        $this->assertSame([0, 3, 6], DB::table('jobs')->orderBy('id')->pluck('available_at')->map(fn ($at) => $at - now()->getTimestamp())->all());

        // As if the worker had died just before marking the run completed.
        FeeInvoiceRun::query()->findOrFail($id)->forceFill(['status' => RunStatus::Running])->save();
        $this->as($this->admin)->postJson("/api/finance/invoice-runs/{$id}/email")->assertStatus(409);
        app()->call([new IssueInvoices($id), 'handle']);
        $this->actingForSchool($this->school);
        $this->assertSame([3, 3], [DB::table('jobs')->count(), FeeInvoiceEmail::query()->count()]);
        $this->assertSame(RunStatus::Completed, FeeInvoiceRun::query()->findOrFail($id)->status);
    }

    public function test_what_changes_while_it_waits_stops_it_and_says_why(): void
    {
        $guardian = $this->guardian('Asha Test', email: 'asha@example.test');
        $this->pupil('Amani', guardian: $guardian);
        $run = $this->runWithQueuedEmails();

        $guardian->update(['email' => 'right@example.test']);
        $this->work();
        $this->assertStringContainsString('address changed', $this->getJson("/api/finance/invoice-runs/{$run}/families")->json('data.families.0.error'));

        $this->assertSame(1, $this->emailRun($run)['queued'], 'Asked again, it goes to the new address.');
        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');
        $this->work();
        $this->assertStringContainsString('Finance module', (string) FeeInvoiceEmail::query()->latest('id')->value('error'));
        app(SchoolModules::class)->set($this->school, Modules::FINANCE, true, null, null, 'Test');

        $this->emailRun($run);
        FeeDocument::query()->update(['status' => 'pending']);
        $this->work();
        $this->assertStringContainsString('no invoice', (string) FeeInvoiceEmail::query()->latest('id')->value('error'));
        $this->assertSame([], $this->mails());
        $this->assertSame([], DB::table('jobs')->where('queue', 'notifications')->pluck('payload')->all());
    }

    public function test_merged_guardians_get_one_email_and_keep_their_history(): void
    {
        $kept = $this->guardian('Asha Test', email: 'asha@example.test');
        $double = $this->guardian('Asha T', '0712000002', 'asha@example.test');
        $this->pupil('Amani', guardian: $kept);
        $this->pupil('Baraka', guardian: $double);
        $run = $this->runWithQueuedEmails();
        $this->assertSame(2, DB::table('jobs')->count());

        app(GuardianService::class)->merge($double, $kept);
        $this->travel(10)->seconds();
        $this->work();
        $this->work();

        $this->assertCount(1, $this->mails());
        $this->assertStringContainsString('Baraka Test', (string) $this->mails()[0]->getTextBody());
        $this->assertSame(2, FeeInvoiceEmail::query()->where('guardian_id', $kept->id)->count());
        $this->assertSame([1, 0], [$this->emails($run)['sent'], $this->emails($run)['to_send']]);
    }

    public function test_a_failed_or_lost_email_can_be_sent_again(): void
    {
        $this->pupil('Amani', guardian: $this->guardian(email: 'asha@example.test'));
        $run = $this->runWithQueuedEmails();
        $first = FeeInvoiceEmail::query()->sole();

        $this->forgetTenant();
        (new InvoiceEmail($this->school->id, $first->id))->failed(new RuntimeException('554 refused asha@example.test'));
        $this->actingForSchool($this->school);
        $this->assertSame(1, $this->emails($run)['failed']);
        $this->assertStringNotContainsString('554', (string) $first->fresh()->error);

        $this->emailRun($run);
        $this->travel(3)->hours();
        $this->assertSame([1, 1], [$this->emails($run)['failed'], $this->emailRun($run)['queued']]);

        // The old jobs turn up after all: only the last one may send.
        $this->work();
        $this->work();
        $this->work();
        $this->assertSame([1, 0], [count($this->mails()), DB::table('jobs')->count()]);
    }

    public function test_one_invoice_is_emailed_to_its_guardian_and_again_when_asked(): void
    {
        $guardian = $this->guardian('Asha Test', email: 'asha@example.test');
        $amani = $this->pupil('Amani', guardian: $guardian);
        $run = $this->invoiceRun()->json('data.id');
        $invoice = FeeDocument::query()->where('student_id', $amani->id)->sole();
        $url = "/api/finance/documents/{$invoice->id}";

        $this->getJson($url)->assertOk()->assertJsonPath('data.email_to', ['name' => 'Asha Test', 'email' => 'asha@example.test'])->assertJsonPath('data.last_emailed', null);
        $this->postJson("{$url}/email")->assertStatus(202)->assertJsonPath('data.sent_to', 'asha@example.test');
        $this->getJson($url)->assertJsonPath('data.last_emailed.status', 'sent')->assertJsonPath('data.last_emailed.recipient', 'asha@example.test');
        $this->assertSame(0, $this->emailRun($run)['queued'], 'The run knows this family has it.');
        $this->postJson("{$url}/email")->assertStatus(202);
        $this->assertCount(2, $this->mails());

        $this->onRealQueue();
        $this->postJson("{$url}/email")->assertStatus(202);
        $this->postJson("{$url}/email")->assertStatus(409);

        $credit = $this->credit($invoice->lines()->firstOrFail(), 100);
        $this->postJson("/api/finance/documents/{$credit->id}/email")->assertStatus(409);
        $guardian->update(['email' => null]);
        $this->travel(3)->hours();
        $this->postJson("{$url}/email")->assertStatus(409);
        $this->getJson($url)->assertJsonPath('data.email_to.email', null);
        GuardianLink::query()->delete();
        $this->postJson("{$url}/email")->assertStatus(409);
    }

    public function test_permissions_and_other_schools(): void
    {
        Notification::fake();
        $this->pupil('Amani', guardian: $this->guardian(email: 'asha@example.test'));
        $run = $this->invoiceRun()->json('data.id');
        $invoice = FeeDocument::query()->sole();
        $batch = ['kind' => 'family_invoices', 'params' => ['run_id' => $run]];

        $this->as($this->staffWith('view_finance'));
        $this->getJson("/api/finance/invoice-runs/{$run}/families")->assertOk();
        $this->postJson("/api/finance/invoice-runs/{$run}/email")->assertForbidden();
        $this->postJson("/api/finance/documents/{$invoice->id}/email")->assertForbidden();
        $this->postJson('/api/finance/print-batches', $batch)->assertForbidden();

        $other = $this->financeSchool('Riverside');
        $this->as(User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $other->id]));
        $this->getJson("/api/finance/invoice-runs/{$run}/families")->assertNotFound();
        $this->postJson("/api/finance/invoice-runs/{$run}/email")->assertNotFound();
        $this->postJson("/api/finance/documents/{$invoice->id}/email")->assertNotFound();
        $this->postJson('/api/finance/print-batches', $batch)->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertSame([0, 0], [FeeInvoiceEmail::query()->count(), FeePrintBatch::query()->withoutGlobalScopes()->count()]);
    }
}

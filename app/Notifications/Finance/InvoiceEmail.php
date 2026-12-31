<?php

declare(strict_types=1);

namespace App\Notifications\Finance;

use App\Domain\Academics\Models\Term;
use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeInvoiceEmail;
use App\Domain\Finance\Printing\FeePrinter;
use App\Domain\Finance\Printing\InvoicePages;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\TenantManager;
use App\Notifications\ElimuPassMail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * A family's invoice for a term, as a PDF. Carries only ids: the invoice is made
 * when the email is sent, as the school it belongs to (a worker has none), so
 * it shows what is owed that minute. Encrypted for the address on it.
 */
class InvoiceEmail extends ElimuPassMail implements ShouldBeEncrypted
{
    use TypedText;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $emailId,
    ) {
        parent::__construct();
    }

    public function type(): string
    {
        return 'fee_invoice';
    }

    public function schoolFor(object $notifiable): ?School
    {
        return School::query()->withTrashed()->find($this->schoolId);
    }

    /** Things change while it waits its turn. The reason is kept for the bursar. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return (bool) $this->asSchool(function (FeeInvoiceEmail $email): bool {
            if ($email->status !== FeeInvoiceEmail::QUEUED) {
                return false;
            }

            $why = match (true) {
                ! app(SchoolModules::class)->enabled($this->schoolId, Modules::FINANCE) => 'The school no longer has the Finance module.',
                // Corrected since, or merged into somebody else: the old address may be a stranger's.
                $email->guardian->email !== $email->recipient => 'The guardian’s email address changed before it was sent.',
                $this->alreadySent($email) => 'The family had already been sent it.',
                $this->page($email) === null => 'Their pupils have no invoice for the term any more.',
                default => null,
            };

            if ($why !== null) {
                $email->fail($why);
            }

            return $why === null;
        });
    }

    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        $this->asSchool(fn (FeeInvoiceEmail $email) => $email->forceFill(['status' => FeeInvoiceEmail::SENT, 'sent_at' => now(), 'error' => null])->save());
    }

    /** Every try failed. What the mail server said is in email_log. */
    public function failed(Throwable $e): void
    {
        $this->asSchool(fn (FeeInvoiceEmail $email) => $email->fail('The email could not be sent.'));
    }

    protected function message(object $notifiable, ?School $school): MailMessage
    {
        [$page, $pdf] = $this->asSchool(function (FeeInvoiceEmail $email): array {
            $page = $this->page($email);

            return [$page, app(FeePrinter::class)->pdf('guardian-invoice', [$page])];
        });

        $message = $this->mailMessage($school)
            ->subject(($school?->name ?? 'School').": invoice for {$page['term']}")
            ->greeting($this->text("Hello {$page['guardian']},"))
            ->line($this->text("The school fees invoice for {$page['term']} is attached."));

        foreach ($page['pupils'] as $pupil) {
            $who = $this->text($pupil['name'].($pupil['class_name'] ? " ({$pupil['class_name']})" : ''));
            $message->line(new HtmlString($who.': **'.Money::format($pupil['due']).'** to pay'));
        }

        if ($page['due'] > 0) {
            $message->line('Total to pay: **'.Money::format($page['due']).'**. The due dates are on the invoice.');

            foreach ($this->typed($page['instructions'], 'How to pay:') as $line) {
                $message->line($line);
            }
        } else {
            $message->line('There is nothing left to pay on this invoice.');
        }

        return $message->attachData($pdf, Str::slug("invoice {$page['term']}").'.pdf', ['mime' => 'application/pdf']);
    }

    /** Two guardians emailed for one run, then merged. One sent before this was asked for is a wanted repeat. */
    private function alreadySent(FeeInvoiceEmail $email): bool
    {
        return $email->fee_invoice_run_id !== null && FeeInvoiceEmail::query()->where('fee_invoice_run_id', $email->fee_invoice_run_id)
            ->where('guardian_id', $email->guardian_id)->where('status', FeeInvoiceEmail::SENT)->where('sent_at', '>', $email->created_at)
            ->whereKeyNot($email->id)->exists();
    }

    private function page(FeeInvoiceEmail $email): ?array
    {
        return app(InvoicePages::class)->guardian($email->guardian, Term::query()->with('academicYear')->findOrFail($email->term_id));
    }

    /**
     * Null when the school or the record is gone.
     *
     * @template T
     *
     * @param  callable(FeeInvoiceEmail): T  $work
     * @return T|null
     */
    private function asSchool(callable $work): mixed
    {
        $school = School::query()->find($this->schoolId);

        return $school === null ? null : app(TenantManager::class)->asSchool($school, function () use ($work): mixed {
            $email = FeeInvoiceEmail::query()->with('guardian')->find($this->emailId);

            return $email === null ? null : $work($email);
        });
    }
}

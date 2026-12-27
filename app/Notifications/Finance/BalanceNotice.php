<?php

declare(strict_types=1);

namespace App\Notifications\Finance;

use App\Domain\Finance\Ledger\Money;
use App\Domain\Tenancy\Models\School;
use App\Notifications\ElimuPassMail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * What a family owes. Sent to a bare address with everything it says already in
 * it, because the worker has no tenant and could not look any of it up.
 * Encrypted on the queue: it names children and their debts.
 */
class BalanceNotice extends ElimuPassMail implements ShouldBeEncrypted
{
    /** @param  list<array{name: string, class: ?string, balance: int}>  $pupils  balances in cents; negative: paid ahead */
    public function __construct(
        public readonly int $schoolId,
        public readonly string $guardianName,
        public readonly array $pupils,
        public readonly int $balance,
        public readonly int $overdue,
        public readonly string $asOf,
        public readonly ?string $paymentInstructions = null,
        public readonly ?string $note = null,
    ) {
        parent::__construct();
    }

    public function type(): string
    {
        return 'fee_balance';
    }

    public function schoolFor(object $notifiable): ?School
    {
        return School::query()->withTrashed()->find($this->schoolId);
    }

    protected function message(object $notifiable, ?School $school): MailMessage
    {
        $name = $school?->name ?? 'School';
        $message = $this->mailMessage($school)
            ->subject("{$name}: fee balance of ".Money::format($this->balance))
            ->greeting($this->text("Hello {$this->guardianName},"));

        foreach ($this->typed($this->note) as $line) {
            $message->line($line);
        }

        $message->line('This is the school fee balance on '.Carbon::parse($this->asOf)->format('j M Y').':');

        foreach ($this->pupils as $pupil) {
            $who = $this->text($pupil['name'].($pupil['class'] ? " ({$pupil['class']})" : ''));
            $message->line(new HtmlString($who.': **'.Money::format(abs($pupil['balance'])).'**'.($pupil['balance'] < 0 ? ' paid ahead' : '')));
        }

        $message->line('Total to pay: **'.Money::format($this->balance).'**'.($this->overdue > 0 ? ', of which '.Money::format(min($this->overdue, $this->balance)).' is overdue.' : '.'));

        foreach ($this->typed($this->paymentInstructions, 'How to pay:') as $line) {
            $message->line($line);
        }

        return $message->line('If you have already paid, please ignore this message or send the school your receipt.');
    }

    /** @return list<HtmlString|string> one per line typed: MailMessage would run them together */
    private function typed(?string $text, ?string $heading = null): array
    {
        $lines = array_filter(array_map(trim(...), preg_split('/\R/u', (string) $text) ?: []), fn (string $l) => $l !== '');

        return $lines === [] ? [] : [...($heading ? [$heading] : []), ...array_map($this->text(...), array_values($lines))];
    }

    /**
     * Typed text, shown exactly as typed. The template is Markdown, so escaping
     * HTML alone would still let "[Pay here](https://...)" become a link. As
     * character references, punctuation has no meaning to Markdown or HTML, and
     * the plain-text part decodes them.
     */
    private function text(string $text): HtmlString
    {
        return new HtmlString((string) preg_replace_callback('/[^\pL\pM\pN\s]/u', fn (array $m) => '&#'.mb_ord($m[0]).';', $text));
    }
}

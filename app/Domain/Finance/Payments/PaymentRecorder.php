<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\PayerType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeSponsor;
use App\Domain\Finance\Models\Guardian;
use App\Domain\People\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Records payments and says whose money they are. Nothing here edits a payment's own amount, date or payer. */
class PaymentRecorder
{
    public function __construct(
        private readonly LedgerAllocator $allocator,
        private readonly SponsorAllocator $sponsors,
        private readonly NumberSequence $numbers,
        private readonly AccountLocks $locks,
        private readonly DepositGuard $deposits,
    ) {}

    /**
     * With a client_key already used, answers with that payment and records nothing.
     *
     * @param  array<string, mixed>  $data  validated by RecordPaymentRequest
     */
    public function record(array $data, User $by): FeePayment
    {
        if ($sent = $this->alreadySent($data)) {
            return $sent;
        }

        $key = PaymentReference::key(PaymentMethod::from($data['method']), $data['reference'] ?? null);
        PaymentReference::refuseIfUsed($key);

        $shares = $data['splits'] ?? [];
        $sponsorId = $data['payer_type'] === PayerType::Sponsor->value ? (int) $data['fee_sponsor_id'] : null;
        $chosen = $data['sponsor_allocations'] ?? [];
        $sponsored = $sponsorId ? $this->sponsors->pupils($sponsorId, array_map(intval(...), array_column($chosen, 'application_id'))) : [];

        try {
            return DB::transaction(function () use ($data, $by, $shares, $sponsorId, $chosen, $sponsored): FeePayment {
                $this->locks->pupils([...array_column($shares, 'student_id'), ...$sponsored]);
                $payment = $this->create($data, $by);

                if ($sponsorId) {
                    // A sponsor's money is never unidentified: what is not for a
                    // named pupil is held on the sponsor's own account.
                    $rest = Money::cents($data['amount']) - $this->total($shares);
                    if ($rest > 0) {
                        $split = $this->split($payment, $rest, $data['received_on'], ['fee_sponsor_id' => $sponsorId]);
                        $this->sponsors->pay($split, $chosen, $sponsored, $by->id);
                    }
                }

                $this->share($payment, $shares, $data['received_on'], $by);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same form sent twice at once: the index let one through.
            if (str_contains($e->getMessage(), 'fee_payments_client_key_unique') && $sent = $this->alreadySent($data)) {
                return $sent;
            }
            // Two desks saved the same slip at once.
            if (PaymentReference::isDuplicate($e)) {
                PaymentReference::refuseIfUsed($key);
            }

            throw $e;
        }
    }

    /**
     * Says whose some or all of a payment's unidentified money is.
     *
     * @param  list<array<string, mixed>>  $shares
     */
    public function identify(FeePayment $payment, array $shares, User $by): FeePayment
    {
        return DB::transaction(function () use ($payment, $shares, $by): FeePayment {
            $payment = $this->locks->payment($payment->id);
            $this->locks->pupils(array_column($shares, 'student_id'));
            $this->ensureStanding($payment);

            $left = UnidentifiedMoney::of($payment);
            if ($this->total($shares) > $left) {
                throw new FinanceRuleViolation($left > 0 ? 'Only '.Money::format($left).' of this payment is unidentified.' : 'All of this payment is already identified.');
            }

            // From today, not the day it was received: until now reports rightly showed it as unidentified.
            $this->share($payment, $shares, max(SchoolDate::today(), $payment->received_on->toDateString()), $by);

            return $payment;
        });
    }

    /**
     * Replaces what one share of a payment is used for. The rest of a pupil's
     * share is settled automatically; the rest of a sponsor's stays held, unless
     * nothing is listed, when their oldest awards are paid.
     *
     * @param  list<array{line_id?: int, application_id?: int, amount: int|float|string}>  $allocations
     */
    public function reallocate(FeePaymentSplit $split, array $allocations, User $by): FeePayment
    {
        $sponsorId = $split->fee_sponsor_id;
        $sponsored = $sponsorId ? $this->sponsors->pupils((int) $sponsorId, array_map(intval(...), array_column($allocations, 'application_id'))) : [];

        return DB::transaction(function () use ($split, $allocations, $by, $sponsorId, $sponsored): FeePayment {
            $payment = $this->locks->payment((int) $split->fee_payment_id);
            // The split's own pupil, not everybody's on the payment: only their account changes.
            $this->locks->pupils([$split->student_id, ...$sponsored]);
            $this->ensureStanding($payment);

            if ($payment->method === PaymentMethod::DepositTransfer) {
                throw new FinanceRuleViolation('This money came from a deposit and stays on the fees it was used for.');
            }
            if ($sponsorId) {
                $this->sponsors->release($split);
                $this->sponsors->pay($split, $allocations, $sponsored, $by->id);

                return $payment;
            }
            if ($split->student_id === null) {
                throw new FinanceRuleViolation('This money was refunded without being identified, so there is nothing to allocate.');
            }

            $this->allocator->release($split);
            $this->allocate($split, $allocations, $by);
            $this->allocator->settle((int) $split->student_id, $by->id);
            $this->deposits->ensureCovered([(int) $split->student_id]);

            return $payment;
        });
    }

    /**
     * The payment row and its receipt number. Pupils must be locked already, and
     * nothing read since: see AccountLocks.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $by): FeePayment
    {
        $method = PaymentMethod::from($data['method']);
        $type = PayerType::from($data['payer_type']);
        $number = $this->numbers->next('RCT', $data['received_on']);
        $payer = match ($type) {
            PayerType::Guardian => isset($data['guardian_id']) ? Guardian::query()->findOrFail($data['guardian_id']) : null,
            PayerType::Sponsor => FeeSponsor::query()->findOrFail($data['fee_sponsor_id']),
            PayerType::Other => null,
        };

        return FeePayment::query()->create([
            'number' => $number,
            'payer_type' => $type,
            'guardian_id' => $type === PayerType::Guardian ? $payer?->id : null,
            'fee_sponsor_id' => $type === PayerType::Sponsor ? $payer?->id : null,
            // Copied, so the receipt still names who paid if the contact changes.
            'payer_name' => $data['payer_name'] ?? $payer?->name,
            'payer_phone' => $data['payer_phone'] ?? $payer?->phone,
            'method' => $method,
            'reference' => $data['reference'] ?? null,
            'client_key' => $data['client_key'] ?? null,
            'client_hash' => isset($data['client_key']) ? $this->hash($data) : null,
            'reference_key' => $method->isReceipt() ? PaymentReference::key($method, $data['reference'] ?? null) : null,
            'amount' => Money::decimal(Money::cents($data['amount'])),
            'received_on' => $data['received_on'],
            'notes' => $data['notes'] ?? null,
            'status' => PaymentStatus::Recorded,
            'recorded_by' => $by->id,
        ]);
    }

    /** @param  array<string, int>  $owner  student_id or fee_sponsor_id, or neither for money refunded unidentified */
    public function split(FeePayment $payment, int $cents, string $on, array $owner = []): FeePaymentSplit
    {
        return FeePaymentSplit::query()->create($owner + [
            'school_id' => $payment->school_id,
            'fee_payment_id' => $payment->id,
            'amount' => Money::decimal($cents),
            'split_on' => $on,
        ]);
    }

    /** @param  list<array<string, mixed>>  $shares */
    private function share(FeePayment $payment, array $shares, string $on, User $by): void
    {
        foreach ($shares as $share) {
            $split = $this->split($payment, Money::cents($share['amount']), $on, ['student_id' => (int) $share['student_id']]);
            // By hand first: settling would put the money on the oldest charge instead.
            $this->allocate($split, $share['allocations'] ?? [], $by);
        }

        foreach (collect($shares)->pluck('student_id')->unique()->sort() as $id) {
            $this->allocator->settle((int) $id, $by->id);
        }
    }

    /** @param  list<array<string, mixed>>  $allocations */
    private function allocate(FeePaymentSplit $split, array $allocations, User $by): void
    {
        $lines = FeeDocumentLine::query()->whereKey(array_column($allocations, 'line_id'))->get()->keyBy('id');

        foreach ($allocations as $allocation) {
            $line = $lines->get((int) ($allocation['line_id'] ?? 0)) ?? throw new FinanceRuleViolation('Choose the charges this pupil\'s money should pay.');
            $this->allocator->allocate($split, $line, Money::cents($allocation['amount']), $by->id);
        }
    }

    /** @param  list<array<string, mixed>>  $shares */
    private function total(array $shares): int
    {
        return (int) array_sum(array_map(fn (array $s) => Money::cents($s['amount']), $shares));
    }

    private function alreadySent(array $data): ?FeePayment
    {
        $sent = isset($data['client_key']) ? FeePayment::query()->where('client_key', $data['client_key'])->first() : null;

        // Changed after the first one went through: it is not the same payment, and
        // answering "saved" would lose the change.
        if ($sent !== null && $sent->client_hash !== $this->hash($data)) {
            throw new FinanceRuleViolation("This was already recorded as receipt {$sent->number}, for ".Money::format(Money::cents($sent->amount)).'. If that is wrong, reverse it and record it again.');
        }

        return $sent;
    }

    /**
     * A fingerprint of all that was sent. Everything counts, not a list of
     * fields that matter: a change left out of the list would be lost while
     * the form is told it was saved.
     *
     * @param  array<string, mixed>  $data
     */
    private function hash(array $data): string
    {
        $plain = function (array $values) use (&$plain): array {
            $clean = [];
            foreach ($values as $key => $value) {
                if ($value !== null && $value !== []) {
                    // 100, "100" and 100.00 are the same money, and 7 and "7" the same pupil.
                    $clean[$key] = is_array($value) ? $plain($value) : ($key === 'amount' ? Money::cents($value) : (string) $value);
                }
            }
            array_is_list($values) ?: ksort($clean);

            return $clean;
        };

        return hash('sha256', json_encode($plain($data), JSON_THROW_ON_ERROR));
    }

    private function ensureStanding(FeePayment $payment): void
    {
        if ($payment->status !== PaymentStatus::Recorded) {
            throw new FinanceRuleViolation("Receipt {$payment->number} was reversed.");
        }
    }
}

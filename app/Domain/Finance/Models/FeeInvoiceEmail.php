<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One family's invoice, emailed or waiting to be. "Sent" means the mail server took it. */
class FeeInvoiceEmail extends Model
{
    use BelongsToSchool;

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** Still waiting this long after its turn: its job was lost, and it may be sent again. */
    private const LOST_AFTER_HOURS = 2;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'send_after' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    public function isWaiting(): bool
    {
        return $this->status === self::QUEUED && $this->send_after->gt(now()->subHours(self::LOST_AFTER_HOURS));
    }

    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', self::QUEUED)->where('send_after', '>', now()->subHours(self::LOST_AFTER_HOURS));
    }

    /** queued, sent or failed, a lost one being failed. */
    public function state(): string
    {
        return $this->status === self::QUEUED && ! $this->isWaiting() ? self::FAILED : $this->status;
    }

    public function fail(string $why): void
    {
        $this->forceFill(['status' => self::FAILED, 'error' => mb_strimwidth($why, 0, 255, '…')])->save();
    }
}

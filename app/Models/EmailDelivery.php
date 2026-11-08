<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmailDelivery extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_PROCESSING = 'PROCESSING';

    public const STATUS_SENT = 'SENT';

    public const STATUS_FAILED = 'FAILED';

    public const TYPE_PARENT_RECEIPT = 'parent_receipt';

    public const TYPE_SCHOOL_RECEIPT = 'school_receipt';

    protected $fillable = ['recipient_email', 'email_type'];

    public static function normalizeRecipient(string $recipientEmail): string
    {
        return mb_strtolower(trim($recipientEmail));
    }

    public static function deliveryKey(int $receiptId, string $emailType, string $recipientEmail): string
    {
        $canonical = json_encode([
            'receipt_id' => $receiptId,
            'email_type' => $emailType,
            'recipient' => self::normalizeRecipient($recipientEmail),
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }

    public static function isValidRecipient(string $recipientEmail): bool
    {
        return filter_var(trim($recipientEmail), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function canTransitionTo(string $status): bool
    {
        return match ($this->status) {
            self::STATUS_PENDING => in_array($status, [self::STATUS_PROCESSING, self::STATUS_FAILED], true),
            self::STATUS_PROCESSING => in_array($status, [self::STATUS_SENT, self::STATUS_FAILED], true),
            self::STATUS_FAILED => in_array($status, [self::STATUS_PROCESSING], true),
            self::STATUS_SENT => $status === self::STATUS_SENT,
            default => false,
        };
    }

    public function transitionTo(string $status): void
    {
        if (! $this->canTransitionTo($status)) {
            throw new LogicException("Invalid email delivery transition from {$this->status} to {$status}.");
        }

        $this->status = $status;
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'last_attempted_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Receipt extends Model
{
    use HasFactory;

    protected $fillable = [];

    public const PDF_STATUS_PENDING = 'PENDING';

    public const PDF_STATUS_PROCESSING = 'PROCESSING';

    public const PDF_STATUS_GENERATED = 'GENERATED';

    public const PDF_STATUS_FAILED = 'FAILED';

    protected $attributes = [
        'pdf_status' => self::PDF_STATUS_PENDING,
        'pdf_attempts' => 0,
    ];

    protected static function booted(): void
    {
        static::updating(function (Receipt $receipt): void {
            if ($receipt->isDirty(['school_id', 'payment_id', 'invoice_id', 'receipt_number', 'snapshot'])) {
                throw new LogicException('Payment receipt snapshots are immutable.');
            }

            if (
                $receipt->getOriginal('pdf_status') === self::PDF_STATUS_GENERATED
                && $receipt->isDirty([
                    'pdf_status',
                    'pdf_attempts',
                    'file_path',
                    'pdf_generated_at',
                    'pdf_processing_started_at',
                    'pdf_failure_reason',
                ])
            ) {
                throw new LogicException('Generated receipt PDFs are immutable.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Payment receipts cannot be deleted.');
        });
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(EmailDelivery::class);
    }

    public function canTransitionPdfTo(string $status): bool
    {
        return match ($this->pdf_status) {
            self::PDF_STATUS_PENDING => $status === self::PDF_STATUS_PROCESSING,
            self::PDF_STATUS_PROCESSING => in_array($status, [
                self::PDF_STATUS_GENERATED,
                self::PDF_STATUS_FAILED,
            ], true),
            self::PDF_STATUS_FAILED => $status === self::PDF_STATUS_PROCESSING,
            self::PDF_STATUS_GENERATED => $status === self::PDF_STATUS_GENERATED,
            default => false,
        };
    }

    public function transitionPdfTo(
        string $status,
        ?string $filePath = null,
        ?string $failureReason = null,
    ): void {
        if ($this->pdf_status === self::PDF_STATUS_GENERATED && $status === self::PDF_STATUS_GENERATED) {
            if ($filePath !== null || $failureReason !== null) {
                throw new LogicException('Generated receipt PDFs cannot be changed.');
            }

            return;
        }

        if (! $this->canTransitionPdfTo($status)) {
            throw new LogicException("Invalid receipt PDF transition from {$this->pdf_status} to {$status}.");
        }

        if ($status === self::PDF_STATUS_PROCESSING) {
            if ($filePath !== null || $failureReason !== null) {
                throw new LogicException('Processing a receipt PDF does not accept completion metadata.');
            }

            $this->pdf_status = $status;
            $this->pdf_attempts = $this->pdf_attempts + 1;
            $this->pdf_processing_started_at = now();
            $this->pdf_generated_at = null;
            $this->pdf_failure_reason = null;

            return;
        }

        if ($status === self::PDF_STATUS_GENERATED) {
            $filePath = $filePath ?? $this->file_path;

            if (! $this->hasValidFilePath($filePath) || $failureReason !== null) {
                throw new LogicException('A valid receipt PDF file path is required.');
            }

            $this->pdf_status = $status;
            $this->file_path = trim($filePath);
            $this->pdf_generated_at = now();
            $this->pdf_processing_started_at = null;
            $this->pdf_failure_reason = null;

            return;
        }

        if ($status === self::PDF_STATUS_FAILED) {
            if ($filePath !== null || $failureReason === null) {
                throw new LogicException('A receipt PDF failure reason is required.');
            }

            $failureReason = $this->sanitizeFailureReason($failureReason);
            $this->pdf_status = $status;
            $this->pdf_processing_started_at = null;
            $this->pdf_failure_reason = $failureReason;
        }
    }

    private function hasValidFilePath(?string $filePath): bool
    {
        return is_string($filePath)
            && trim($filePath) !== ''
            && ! str_contains($filePath, "\0")
            && mb_strlen($filePath) <= 255;
    }

    private function sanitizeFailureReason(string $failureReason): string
    {
        $sanitized = strip_tags(trim($failureReason));
        $sanitized = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $sanitized) ?? '';
        $sanitized = trim(preg_replace('/\s+/u', ' ', $sanitized) ?? '');

        if ($sanitized === '') {
            throw new LogicException('A receipt PDF failure reason is required.');
        }

        return mb_substr($sanitized, 0, 500);
    }

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'generated_at' => 'datetime',
            'emailed_at' => 'datetime',
            'pdf_attempts' => 'integer',
            'pdf_processing_started_at' => 'datetime',
            'pdf_generated_at' => 'datetime',
        ];
    }
}

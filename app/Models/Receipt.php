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

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Payment receipt snapshots are immutable.');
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

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'generated_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }
}

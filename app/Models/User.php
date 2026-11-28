<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_SCHOOL_ADMIN = 'SCHOOL_ADMIN';

    public const ROLE_ACCOUNTANT = 'ACCOUNTANT';

    /**
     * @var list<string>
     */
    public const STAFF_ROLES = [self::ROLE_SCHOOL_ADMIN, self::ROLE_ACCOUNTANT];

    public const STATUS_ACTIVE = 'active';

    /**
     * Determine whether the user is active staff assigned to a school with one of the given roles.
     */
    public function isActiveStaff(string ...$roles): bool
    {
        return $this->school_id !== null
            && $this->status === self::STATUS_ACTIVE
            && in_array($this->role, $roles, true);
    }

    /**
     * Determine whether the user is active staff with one of the given roles in the record's school.
     */
    public function isActiveStaffFor(Model $record, string ...$roles): bool
    {
        return $this->isActiveStaff(...$roles)
            && (int) $this->school_id === (int) $record->getAttribute('school_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function verifiedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'verified_by');
    }

    public function recordedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'recorded_by');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_enabled' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}

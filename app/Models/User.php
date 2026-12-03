<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_EMPLOYEE = 'employee';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_INACTIVE = 'inactive';

    public const ROLES = [
        self::ROLE_SUPER_ADMIN => 'Super Admin',
        self::ROLE_EMPLOYEE => 'Karyawan',
    ];

    public const STATUSES = [
        self::STATUS_PENDING => 'Menunggu Persetujuan',
        self::STATUS_ACTIVE => 'Aktif',
        self::STATUS_REJECTED => 'Ditolak',
        self::STATUS_INACTIVE => 'Nonaktif',
    ];

    /**
     * Hanya kolom profil biasa yang boleh di-mass-assign.
     * role, status, can_view_all_transactions, approved_by, dst. sengaja
     * TIDAK dimasukkan; ubah lewat method eksplisit di bawah.
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'avatar_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'can_view_all_transactions' => 'boolean',
            'must_change_password' => 'boolean',
            'approved_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /* ----------------------------------------------------------------
     | Relasi
     | ---------------------------------------------------------------- */

    public function approver(): BelongsTo
    {
        return $this->belongsTo(self::class, 'approved_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(ParkingTransaction::class, 'employee_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ParkingPayment::class, 'employee_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /* ----------------------------------------------------------------
     | Scope
     | ---------------------------------------------------------------- */

    public function scopeSuperAdmins(Builder $query): Builder
    {
        return $query->where('role', self::ROLE_SUPER_ADMIN);
    }

    public function scopeEmployees(Builder $query): Builder
    {
        return $query->where('role', self::ROLE_EMPLOYEE);
    }

    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /* ----------------------------------------------------------------
     | Helper role dan status
     | ---------------------------------------------------------------- */

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    public function isEmployee(): bool
    {
        return $this->role === self::ROLE_EMPLOYEE;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function isInactive(): bool
    {
        return $this->status === self::STATUS_INACTIVE;
    }

    /** Hanya akun berstatus active yang boleh login. */
    public function canLogin(): bool
    {
        return $this->isActive();
    }

    /**
     * Super admin selalu boleh melihat semua transaksi. Karyawan hanya boleh
     * jika diberi hak khusus oleh super admin.
     */
    public function canViewAllTransactions(): bool
    {
        return $this->isSuperAdmin() || $this->can_view_all_transactions;
    }

    /* ----------------------------------------------------------------
     | Aksi perubahan status (eksplisit, bukan mass-assignment)
     | ---------------------------------------------------------------- */

    public function approve(self $approver): void
    {
        $this->forceFill([
            'status' => self::STATUS_ACTIVE,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'rejection_reason' => null,
        ])->save();
    }

    public function reject(self $by, ?string $reason = null): void
    {
        $this->forceFill([
            'status' => self::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'approved_by' => null,
            'approved_at' => null,
        ])->save();
    }

    public function activate(self $by): void
    {
        $attributes = [
            'status' => self::STATUS_ACTIVE,
            'rejection_reason' => null,
        ];

        if (! $this->approved_at) {
            $attributes['approved_by'] = $by->id;
            $attributes['approved_at'] = now();
        }

        $this->forceFill($attributes)->save();
    }

    public function deactivate(): void
    {
        $this->forceFill(['status' => self::STATUS_INACTIVE])->save();
    }

    public function changeRole(string $role): void
    {
        if (! array_key_exists($role, self::ROLES)) {
            throw new \InvalidArgumentException("Role tidak valid: {$role}");
        }

        $this->forceFill(['role' => $role])->save();
    }

    public function grantAllTransactionsAccess(bool $granted = true): void
    {
        $this->forceFill(['can_view_all_transactions' => $granted])->save();
    }

    public function recordLogin(?string $ip = null): void
    {
        $this->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
        ])->save();
    }

    /* ----------------------------------------------------------------
     | Accessor
     | ---------------------------------------------------------------- */

    protected function roleLabel(): Attribute
    {
        return Attribute::get(fn () => self::ROLES[$this->role] ?? $this->role);
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(fn () => self::STATUSES[$this->status] ?? $this->status);
    }

    protected function avatarUrl(): Attribute
    {
        return Attribute::get(
            fn () => $this->avatar_path ? asset('storage/' . $this->avatar_path) : null
        );
    }

    protected function initials(): Attribute
    {
        return Attribute::get(function () {
            $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];
            $letters = array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)), array_slice($parts, 0, 2));

            return implode('', $letters) ?: '?';
        });
    }
}

<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    private ?bool $cpcItFunctionEmployee = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'epf_number',
        'name',
        'email',
        'phone',
        'role',
        'profile_picture',
        'password',
        'employee_id',
        'branch_id',
        'is_locked',
        'failed_login_attempts',
        'locked_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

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
            'is_locked' => 'boolean',
            'failed_login_attempts' => 'integer',
            'locked_at' => 'datetime',
        ];
    }

    /**
     * The employee linked to this login account.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(
            Employee::class,
            'employee_id',
            'id'
        );
    }

    public function isRefineryEmployee(): bool
    {
        if (strtolower(trim((string) $this->role)) !== 'employee') {
            return false;
        }

        $employee = $this->employee;

        if (! $employee && $this->epf_number) {
            $employee = Employee::where('epf_no', $this->epf_number)->first();
        }

        return $employee?->isRefinery() === true;
    }

    public function isCpcItFunctionEmployee(): bool
    {
        if ($this->cpcItFunctionEmployee !== null) {
            return $this->cpcItFunctionEmployee;
        }

        if (! in_array(
            strtolower(trim((string) $this->role)),
            ['employee', 'admin'],
            true
        )) {
            return $this->cpcItFunctionEmployee = false;
        }

        $employee = $this->employee;
        $epf = strtoupper(trim((string) (
            $employee?->epf_no ?: $this->epf_number
        )));

        if (preg_match('/^EPF([0-9]{5})$/', $epf, $matches)) {
            $normalizedEpf = $matches[1];
        } elseif (preg_match('/^[0-9]{5}$/', $epf)) {
            $normalizedEpf = $epf;
        } else {
            return $this->cpcItFunctionEmployee = false;
        }

        return $this->cpcItFunctionEmployee = DB::table('cpc_master_employees')
            ->where('source_function_id', Employee::CPC_IT_FUNCTION_ID)
            ->whereIn('source_epf_no', [
                $epf,
                $normalizedEpf,
                'EPF' . $normalizedEpf,
            ])
            ->exists();
    }

    public function hasStandardAdminAccess(): bool
    {
        $role = strtolower(trim((string) $this->role));

        return in_array($role, ['admin', 'super_admin'], true)
            || $this->isCpcItFunctionEmployee();
    }

    public function canCreateInventoryItems(): bool
    {
        return strtolower(trim((string) $this->role)) === 'super_admin'
            || $this->isCpcItFunctionEmployee();
    }

    /**
     * The branch assigned directly to this user account.
     *
     * Used for location-specific administrator access.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'branch_id',
            'id'
        );
    }

    /**
     * Determine whether the account is locked.
     */
    public function isLocked(): bool
    {
        return $this->is_locked === true;
    }

    /**
     * Lock the account.
     */
    public function lockAccount(): void
    {
        $this->update([
            'is_locked' => true,
            'locked_at' => now(),
        ]);
    }

    /**
     * Unlock the account and reset failed login attempts.
     */
    public function unlockAccount(): void
    {
        $this->update([
            'is_locked' => false,
            'failed_login_attempts' => 0,
            'locked_at' => null,
        ]);
    }
}
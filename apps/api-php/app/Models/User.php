<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table `users` (Prisma model User). */
class User extends BaseModel
{
    protected $table = 'users';

    protected $hidden = ['password_hash', 'totp_secret'];

    protected $casts = [
        'failed_login_attempts' => 'integer',
        'locked_at' => 'datetime',
        'force_password_change' => 'boolean',
        'totp_enabled' => 'boolean',
        'last_login_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class, 'user_id');
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class, 'user_id');
    }

    public function otpChallenges(): HasMany
    {
        return $this->hasMany(OtpChallenge::class, 'user_id');
    }
}

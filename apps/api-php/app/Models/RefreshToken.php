<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table `refresh_tokens` (Prisma model RefreshToken). */
class RefreshToken extends BaseModel
{
    protected $table = 'refresh_tokens';

    const UPDATED_AT = null;

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

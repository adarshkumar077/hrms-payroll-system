<?php

namespace App\Services\Auth;

/** Port of apps/api/src/auth/protected-super-admin.ts. */
final class ProtectedSuperAdmin
{
    public const LOGIN_IDS = ['admin@eitf.in', 'superadmin'];

    public const EMAILS = ['admin@eitf.in', 'superadmin@company.com'];

    public const MESSAGE = 'The primary Super Admin account is protected and cannot be modified by others.';

    public static function isProtected(?string $loginId, ?string $email): bool
    {
        return ($loginId !== null && $loginId !== '' && in_array(strtolower(trim($loginId)), self::LOGIN_IDS, true))
            || ($email !== null && $email !== '' && in_array(strtolower(trim($email)), self::EMAILS, true));
    }
}

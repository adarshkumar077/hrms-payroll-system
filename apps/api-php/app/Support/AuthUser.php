<?php

namespace App\Support;

/**
 * The signed-in user, same shape as Nest's AuthUser (apps/api/src/auth/decorators/current-user.decorator.ts).
 * Read it in controllers with AuthUser::of($request).
 */
final class AuthUser
{
    /**
     * @param  string[]  $roles
     * @param  string[]  $moduleAccess
     */
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public readonly ?string $email,
        public readonly ?string $mobile,
        public readonly ?string $displayName,
        public readonly array $roles,
        public readonly ?string $employeeId,
        public readonly array $moduleAccess,
        public readonly bool $forcePasswordChange,
        public readonly string $status,
    ) {}

    public static function of(\Illuminate\Http\Request $request): self
    {
        $user = $request->attributes->get('authUser');
        if (! $user instanceof self) {
            throw new \App\Exceptions\ApiException(401, 'Unauthorized');
        }

        return $user;
    }

    public function hasRole(string ...$roles): bool
    {
        return count(array_intersect($roles, $this->roles)) > 0;
    }

    public function isPrivileged(): bool
    {
        return $this->hasRole('SUPER_ADMIN', 'ADMIN', 'HR');
    }
}

<?php

namespace App\Services\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * HS256 access tokens, identical to Nest's (`{ sub, companyId, roles }`, signed with
 * JWT_ACCESS_SECRET), so tokens from either backend are accepted by both during parity testing.
 */
final class AccessToken
{
    public static function secret(): string
    {
        $secret = (string) env('JWT_ACCESS_SECRET', '');
        if (strlen($secret) < 32) {
            throw new \RuntimeException('JWT_ACCESS_SECRET must be set (at least 32 characters).');
        }

        return $secret;
    }

    /** @param string[] $roles */
    public static function issue(string $userId, string $companyId, array $roles, int $ttlSeconds): string
    {
        $now = time();

        return JWT::encode([
            'sub' => $userId,
            'companyId' => $companyId,
            'roles' => array_values($roles),
            'iat' => $now,
            'exp' => $now + max(300, $ttlSeconds),
        ], self::secret(), 'HS256');
    }

    /** @return array{sub:string, companyId:string}|null  null when invalid or expired */
    public static function decode(string $token): ?array
    {
        try {
            $payload = (array) JWT::decode($token, new Key(self::secret(), 'HS256'));
        } catch (\Throwable) {
            return null;
        }
        if (! is_string($payload['sub'] ?? null) || ! is_string($payload['companyId'] ?? null)) {
            return null;
        }

        return ['sub' => $payload['sub'], 'companyId' => $payload['companyId']];
    }
}

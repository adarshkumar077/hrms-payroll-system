<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Never let a test touch the real/demo database.
        $db = config('database.connections.'.config('database.default').'.database');
        if ($db !== 'eitf_hrms_php_test') {
            $this->fail("Refusing to run tests against database '{$db}' (expected eitf_hrms_php_test).");
        }
    }

    /**
     * Authorization header for a test user (real signed JWT, same as production).
     * Tests that need a user create it with Tests\Support\Fixtures.
     */
    protected function authHeaders(\App\Models\User|string $user, array $roles = []): array
    {
        $u = is_string($user) ? \App\Models\User::findOrFail($user) : $user;
        $token = \App\Services\Auth\AccessToken::issue($u->id, $u->company_id, $roles, 3600);

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}

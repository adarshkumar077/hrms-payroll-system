<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Mail\MailService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures;
use Tests\TestCase;

/** Shared helpers for the auth feature tests (ports of apps/api/src/auth/*.spec.ts + otp e2e). */
abstract class AuthTestCase extends TestCase
{
    use DatabaseTransactions;

    public const PASSWORD = 'Passw0rd!Test'; // Fixtures::user() password

    protected Company $co;

    /** @var array<int, array<string, mixed>> emails captured by the fake SMTP transport */
    protected array $sentMail = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->co = Fixtures::company();
        $this->sentMail = [];
        $sent = &$this->sentMail;
        $this->app->instance(MailService::class, new MailService(
            function (array $msg) use (&$sent) {
                $sent[] = $msg;

                return '<m'.count($sent).'@test>';
            },
            fn () => null,
            true,
        ));
    }

    protected function setting(string $key, mixed $value): void
    {
        Settings::put($this->co->id, $key, $value);
    }

    protected function user(string $role = 'EMPLOYEE', ?Employee $emp = null, array $attrs = []): User
    {
        return Fixtures::user($this->co, $role, $emp, $attrs);
    }

    protected function login(string $identifier, string $password = self::PASSWORD, array $extra = [], array $headers = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', array_merge(
            ['identifier' => $identifier, 'password' => $password, 'companyId' => $this->co->id],
            $extra,
        ), $headers);
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    protected function userRow(string $id): object
    {
        return DB::table('users')->where('id', $id)->first();
    }

    /** Asserts the Nest AllExceptionsFilter shape. */
    protected function assertApiError(TestResponse $r, int $status, ?string $message = null, ?string $code = null): void
    {
        $r->assertStatus($status);
        $r->assertJsonStructure(['statusCode', 'message', 'requestId', 'timestamp', 'path']);
        $r->assertJsonPath('statusCode', $status);
        if ($message !== null) {
            $this->assertMatchesRegularExpression($message, (string) $r->json('message'));
        }
        if ($code !== null) {
            $r->assertJsonPath('code', $code);
        }
    }
}

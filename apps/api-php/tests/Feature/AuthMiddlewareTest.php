<?php

namespace Tests\Feature;

use App\Support\AuthUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\Fixtures;
use Tests\TestCase;

class AuthMiddlewareTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('auth.jwt')->get('api/v1/_test/me', fn (Request $r) => response()->json(['roles' => AuthUser::of($r)->roles]));
        Route::middleware(['auth.jwt', 'roles:HR,ADMIN'])->get('api/v1/_test/hr', fn () => response()->json(['ok' => true]));
    }

    public function test_missing_or_bad_token_is_401(): void
    {
        $this->getJson('/api/v1/_test/me')->assertStatus(401)->assertJsonPath('message', 'Unauthorized');
        $this->getJson('/api/v1/_test/me', ['Authorization' => 'Bearer nope'])->assertStatus(401);
    }

    public function test_valid_token_loads_user_and_roles(): void
    {
        $co = Fixtures::company();
        $hr = Fixtures::user($co, 'HR');
        $this->getJson('/api/v1/_test/me', $this->authHeaders($hr))->assertOk()->assertJsonPath('roles', ['HR']);
        $this->getJson('/api/v1/_test/hr', $this->authHeaders($hr))->assertOk();
    }

    public function test_role_mismatch_is_403_and_inactive_user_is_401(): void
    {
        $co = Fixtures::company();
        $emp = Fixtures::user($co, 'EMPLOYEE', Fixtures::employee($co));
        $this->getJson('/api/v1/_test/hr', $this->authHeaders($emp))->assertStatus(403);

        $gone = Fixtures::user($co, 'HR', null, ['status' => 'INACTIVE']);
        $this->getJson('/api/v1/_test/me', $this->authHeaders($gone))->assertStatus(401);
    }
}

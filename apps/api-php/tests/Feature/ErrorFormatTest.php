<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorFormatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::prefix('api/v1/_t')->group(function () {
            Route::post('validate', function (\Illuminate\Http\Request $r) {
                $r->validate(['email' => 'required|email', 'age' => 'required|integer']);
            });
            Route::get('conflict', fn () => throw new ApiException(409, 'Payroll already approved.', 'PAYROLL_LOCKED'));
            Route::get('forbidden', fn () => throw new ApiException(403, ''));
            Route::get('boom', fn () => throw new \RuntimeException('kaboom detail'));
            Route::get('missing', fn () => \App\Models\Company::query()->findOrFail('nope'));
        });
    }

    private function assertEnvelope($res, int $status, string $path): void
    {
        $res->assertStatus($status);
        $j = $res->json();
        $this->assertSame($status, $j['statusCode']);
        $this->assertIsString($j['message']);
        $this->assertSame(8, strlen($j['requestId']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $j['timestamp']);
        $this->assertSame($path, $j['path']);
    }

    public function test_unknown_route_is_404_cannot_get(): void
    {
        $res = $this->getJson('/api/v1/nope');
        $this->assertEnvelope($res, 404, '/api/v1/nope');
        $this->assertSame('Cannot GET /api/v1/nope', $res->json('message'));
    }

    public function test_validation_errors_are_400_with_joined_message(): void
    {
        $res = $this->postJson('/api/v1/_t/validate', []);
        $this->assertEnvelope($res, 400, '/api/v1/_t/validate');
        $this->assertSame(
            'The email field is required., The age field is required.',
            $res->json('message')
        );
        $this->assertArrayNotHasKey('error', $res->json());
    }

    public function test_api_exception_carries_code(): void
    {
        $res = $this->getJson('/api/v1/_t/conflict');
        $this->assertEnvelope($res, 409, '/api/v1/_t/conflict');
        $this->assertSame('Payroll already approved.', $res->json('message'));
        $this->assertSame('PAYROLL_LOCKED', $res->json('code'));
    }

    public function test_empty_403_falls_back_to_permission_denied_text(): void
    {
        $res = $this->getJson('/api/v1/_t/forbidden');
        $this->assertSame(403, $res->json('statusCode'));
        $this->assertNotSame('', $res->json('message'));
    }

    public function test_unknown_error_is_500_with_detail(): void
    {
        $res = $this->getJson('/api/v1/_t/boom');
        $this->assertEnvelope($res, 500, '/api/v1/_t/boom');
        $this->assertSame('kaboom detail', $res->json('message'));
    }

    public function test_model_not_found_is_404(): void
    {
        $res = $this->getJson('/api/v1/_t/missing');
        $this->assertEnvelope($res, 404, '/api/v1/_t/missing');
        $this->assertSame('Record not found.', $res->json('message'));
    }
}

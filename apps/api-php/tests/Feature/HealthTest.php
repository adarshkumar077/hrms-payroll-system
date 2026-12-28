<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_matches_nest_shape(): void
    {
        $res = $this->getJson('/api/v1/health');

        $res->assertOk()->assertJsonStructure([
            'status', 'service', 'version', 'db', 'redis', 'uptimeSec',
            'memoryMb' => ['rss', 'heapUsed'], 'ts',
        ]);
        $this->assertSame('ok', $res->json('status'));
        $this->assertSame('eitf-hrms-api', $res->json('service'));
        $this->assertSame('ok', $res->json('db'));
        $this->assertSame('skipped', $res->json('redis'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $res->json('ts'));
    }

    public function test_health_503_when_db_down(): void
    {
        config(['database.connections.pgsql.port' => 1]);
        \Illuminate\Support\Facades\DB::purge('pgsql');

        $res = $this->getJson('/api/v1/health');

        $res->assertStatus(503);
        $this->assertSame('Service Unavailable Exception', $res->json('message'));
        $this->assertSame(503, $res->json('statusCode'));
    }
}

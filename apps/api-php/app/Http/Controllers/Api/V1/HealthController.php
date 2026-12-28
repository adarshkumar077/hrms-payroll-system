<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Port of apps/api/src/health/health.controller.ts (GET /api/v1/health, public). */
class HealthController extends Controller
{
    public function check()
    {
        $db = 'ok';
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $db = 'error';
        }

        $body = [
            'status' => $db === 'ok' ? 'ok' : 'degraded',
            'service' => 'eitf-hrms-api',
            'version' => config('app.version', '0.1.0'),
            'db' => $db,
            'redis' => 'skipped', // no Redis on the PHP stack
            'uptimeSec' => $this->uptimeSec(),
            'memoryMb' => [
                'rss' => (int) round(memory_get_peak_usage(true) / 1024 / 1024),
                'heapUsed' => (int) round(memory_get_usage() / 1024 / 1024),
            ],
            'ts' => gmdate('Y-m-d\TH:i:s').'.'.sprintf('%03d', (int) (fmod(microtime(true), 1) * 1000)).'Z',
        ];

        if ($db === 'error') {
            // Nest throws ServiceUnavailableException(body); its filter reduces that to this message.
            throw new ApiException(503, 'Service Unavailable Exception');
        }

        return new JsonResponse($body);
    }

    /** PHP has no long-lived process: seconds since this health probe first ran (best effort). */
    private function uptimeSec(): int
    {
        try {
            $started = Cache::rememberForever('health.started_at', fn () => time());

            return max(0, time() - (int) $started);
        } catch (Throwable) {
            return 0;
        }
    }
}

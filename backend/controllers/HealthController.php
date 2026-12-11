<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\SystemService;

final class HealthController extends BaseController
{
    private SystemService $system;

    public function __construct(SystemService $system)
    {
        $this->system = $system;
    }

    /**
     * GET /api/health — public; 200 when healthy, 503 otherwise.
     */
    public function show(Request $request): Response
    {
        $health = $this->system->health();
        if ($health['healthy']) {
            return Response::success($health['data']);
        }
        return Response::error(
            503,
            'service_degraded',
            'The API is running but the database is not available.',
            $health['data'],
            (string) $request->attribute('request_id')
        );
    }
}

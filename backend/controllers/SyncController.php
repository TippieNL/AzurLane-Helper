<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\SyncService;

final class SyncController extends BaseController
{
    private SyncService $sync;

    public function __construct(SyncService $sync)
    {
        $this->sync = $sync;
    }

    /**
     * GET /api/sync/status
     */
    public function status(Request $request): Response
    {
        return Response::success($this->sync->status());
    }
}

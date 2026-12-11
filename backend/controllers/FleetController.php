<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Services\FleetService;

final class FleetController extends BaseController
{
    private FleetService $fleets;

    public function __construct(FleetService $fleets)
    {
        $this->fleets = $fleets;
    }

    public function index(Request $request): Response
    {
        $result = $this->fleets->list($request->queryAll(), Pagination::fromRequest($request, 50, 200));
        return Response::success($result['items'], $result['meta']);
    }

    public function show(Request $request): Response
    {
        return Response::success($this->fleets->get($this->id($request)));
    }

    public function store(Request $request): Response
    {
        return Response::success($this->fleets->create($this->jsonObject($request)), [], 201);
    }

    public function update(Request $request): Response
    {
        return Response::success($this->fleets->update($this->id($request), $this->jsonObject($request)));
    }

    public function destroy(Request $request): Response
    {
        return Response::success($this->fleets->delete($this->id($request)));
    }
}

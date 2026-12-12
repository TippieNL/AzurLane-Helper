<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Services\ShipService;

final class ShipController extends BaseController
{
    private ShipService $ships;

    public function __construct(ShipService $ships)
    {
        $this->ships = $ships;
    }

    public function index(Request $request): Response
    {
        $result = $this->ships->list($request->queryAll(), Pagination::fromRequest($request, 50, 500));
        return Response::success($result['items'], $result['meta']);
    }

    public function show(Request $request): Response
    {
        return Response::success($this->ships->get($this->id($request)));
    }

    public function store(Request $request): Response
    {
        return Response::success($this->ships->create($this->jsonObject($request)), [], 201);
    }

    public function update(Request $request): Response
    {
        return Response::success($this->ships->update($this->id($request), $this->jsonObject($request)));
    }

    public function destroy(Request $request): Response
    {
        return Response::success($this->ships->delete($this->id($request)));
    }
}

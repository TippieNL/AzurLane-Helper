<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Services\EquipmentService;

final class EquipmentController extends BaseController
{
    private EquipmentService $equipment;

    public function __construct(EquipmentService $equipment)
    {
        $this->equipment = $equipment;
    }

    public function index(Request $request): Response
    {
        $result = $this->equipment->list($request->queryAll(), Pagination::fromRequest($request, 50, 500));
        return Response::success($result['items'], $result['meta']);
    }

    public function show(Request $request): Response
    {
        return Response::success($this->equipment->get($this->id($request)));
    }

    public function store(Request $request): Response
    {
        return Response::success($this->equipment->create($this->jsonObject($request)), [], 201);
    }

    public function update(Request $request): Response
    {
        return Response::success($this->equipment->update($this->id($request), $this->jsonObject($request)));
    }

    public function destroy(Request $request): Response
    {
        return Response::success($this->equipment->delete($this->id($request)));
    }
}

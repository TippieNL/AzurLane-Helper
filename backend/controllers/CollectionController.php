<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Core\Rule;
use App\Core\Validator;
use App\Services\CollectionService;

final class CollectionController extends BaseController
{
    private CollectionService $collection;

    public function __construct(CollectionService $collection)
    {
        $this->collection = $collection;
    }

    /**
     * GET /api/collection/stats[?history_days=30]
     */
    public function stats(Request $request): Response
    {
        $params = Validator::validate($request->queryAll(), ['history_days' => Rule::int(0, 366)->default(0)]);
        return Response::success($this->collection->stats((int) $params['history_days']));
    }

    /**
     * GET /api/collection/missing — reference ships not in the owned collection.
     */
    public function missing(Request $request): Response
    {
        $result = $this->collection->missing($request->queryAll(), Pagination::fromRequest($request, 50, 500));
        return Response::success($result['items'], $result['meta']);
    }
}

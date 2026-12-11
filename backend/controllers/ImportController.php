<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ImportHistoryRepository;
use App\Services\ImportService;

/**
 * Imports accept the file either as the raw request body or as a
 * multipart/form-data upload in the "file" field.
 */
final class ImportController extends BaseController
{
    private ImportService $imports;
    private ImportHistoryRepository $history;

    public function __construct(ImportService $imports, ImportHistoryRepository $history)
    {
        $this->imports = $imports;
        $this->history = $history;
    }

    /**
     * POST /api/import/json[?dry_run=1&mode=merge|replace&confirm=replace&on_duplicate=update|skip&strict=1]
     */
    public function json(Request $request): Response
    {
        $options = ImportService::options($request->queryAll());
        $payload = $request->payload('file');
        $options['filename'] = $payload['filename'];
        $options['token_id'] = $this->tokenId($request);
        return Response::success($this->imports->importJson($payload['content'], $options));
    }

    /**
     * POST /api/import/csv?type=ships|equipment[&dry_run=1...]
     */
    public function csv(Request $request): Response
    {
        $options = ImportService::options($request->queryAll());
        $payload = $request->payload('file');
        $options['filename'] = $payload['filename'];
        $options['token_id'] = $this->tokenId($request);
        return Response::success($this->imports->importCsv($payload['content'], (string) $options['type'], $options));
    }

    /**
     * GET /api/import/history
     */
    public function history(Request $request): Response
    {
        $page = Pagination::fromRequest($request, 20, 100);
        $result = $this->history->paginate($page);
        return Response::success($result['rows'], ['pagination' => $page->meta($result['total'])]);
    }
}

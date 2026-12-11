<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination;
use App\Core\Request;
use App\Core\Response;
use App\Core\Str;
use App\Services\ReferenceService;
use App\Services\ReferenceSyncService;

final class ReferenceController extends BaseController
{
    private ReferenceService $reference;
    private ReferenceSyncService $syncService;

    public function __construct(ReferenceService $reference, ReferenceSyncService $syncService)
    {
        $this->reference = $reference;
        $this->syncService = $syncService;
    }

    /**
     * GET /api/reference/ships
     */
    public function index(Request $request): Response
    {
        $result = $this->reference->list($request->queryAll(), Pagination::fromRequest($request, 50, 500));
        return Response::success($result['items'], $result['meta']);
    }

    /**
     * GET /api/reference/ships/{game_id}
     */
    public function show(Request $request): Response
    {
        return Response::success($this->reference->get($this->id($request, 'game_id')));
    }

    /**
     * GET /api/reference/enums — allowed values for clients.
     */
    public function enums(Request $request): Response
    {
        return Response::success($this->reference->enums());
    }

    /**
     * POST /api/reference/sync[?force=1][&prune=1]
     * Without a body: downloads ships.json from the configured URL.
     * With a body or "file" upload: imports the uploaded ships.json.
     * prune=1 removes reference ships that are missing from the document.
     */
    public function sync(Request $request): Response
    {
        $tokenId = $this->tokenId($request);
        $hasUpload = $request->contentType() === 'multipart/form-data' || (int) $request->contentLength() > 0;

        if ($hasUpload) {
            $payload = $request->payload('file');
            $version = $request->query('version');
            $result = $this->syncService->syncFromJson(
                $payload['content'],
                is_string($version) && $version !== '' ? Str::limit($version, 40) : null,
                'upload' . ($payload['filename'] !== null ? ':' . $payload['filename'] : ''),
                $tokenId,
                $request->queryBool('prune')
            );
        } else {
            $result = $this->syncService->syncFromRemote($request->queryBool('force'), $tokenId, $request->queryBool('prune'));
        }
        return Response::success($result);
    }
}

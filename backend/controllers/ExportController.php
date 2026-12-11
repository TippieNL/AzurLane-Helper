<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Rule;
use App\Core\Validator;
use App\Repositories\SyncHistoryRepository;
use App\Services\ExportService;

final class ExportController extends BaseController
{
    private ExportService $export;
    private SyncHistoryRepository $sync;

    public function __construct(ExportService $export, SyncHistoryRepository $sync)
    {
        $this->export = $export;
        $this->sync = $sync;
    }

    /**
     * GET /api/export/json — full backup document.
     * With ?download=1 the bare document is returned as a file attachment
     * (re-importable through POST /api/import/json).
     */
    public function json(Request $request): Response
    {
        $document = $this->export->document();
        $this->sync->record('export', 'success', 'json', [
            'processed' => $document['counts']['ships'] + $document['counts']['equipment'] + $document['counts']['fleets'],
        ], 'JSON export', $this->tokenId($request));

        if ($request->queryBool('download')) {
            $body = (string) json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            return Response::raw($body, 'application/json; charset=utf-8', 200, [
                'Content-Disposition' => 'attachment; filename="azurlane-companion-' . gmdate('Ymd-His') . '.json"',
            ]);
        }
        return Response::success($document);
    }

    /**
     * GET /api/export/csv?type=ships|equipment
     */
    public function csv(Request $request): Response
    {
        $params = Validator::validate($request->queryAll(), [
            'type' => Rule::enum(['ships', 'equipment'])->default('ships'),
        ]);
        $type = (string) $params['type'];
        $csv = $type === 'equipment' ? $this->export->equipmentCsv() : $this->export->shipsCsv();
        $this->sync->record('export', 'success', 'csv:' . $type, [], 'CSV export (' . $type . ')', $this->tokenId($request));

        return Response::raw("\xEF\xBB\xBF" . $csv, 'text/csv; charset=utf-8', 200, [
            'Content-Disposition' => 'attachment; filename="azurlane-' . $type . '-' . gmdate('Ymd-His') . '.csv"',
        ]);
    }
}

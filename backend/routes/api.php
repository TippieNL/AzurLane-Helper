<?php

declare(strict_types=1);

/**
 * API route table.
 *
 * Route options:
 *   auth      required token scope: read < write < admin (omit for public routes)
 *   max_body  request body limit in bytes (defaults to security.max_body_bytes)
 *
 * The /api/* paths are virtual: every request is routed through index.php.
 * Do not create physical /api/... directories — Apache would serve those
 * directories instead of rewriting the request to the router.
 *
 * @var \App\Core\Router $router
 * @var \App\Core\Config $config
 */

use App\Controllers\CollectionController;
use App\Controllers\EquipmentController;
use App\Controllers\ExportController;
use App\Controllers\FleetController;
use App\Controllers\HealthController;
use App\Controllers\ImportController;
use App\Controllers\ReferenceController;
use App\Controllers\ShipController;
use App\Controllers\SyncController;
use App\Controllers\SystemController;

$importLimit = (int) $config->get('security.max_import_bytes', 10485760);

// --- Public -----------------------------------------------------------------
$router->get('/api/health', [HealthController::class, 'show']);

// --- Read (Claude/MCP tokens use this scope) ----------------------------------
$router->group('/api', ['auth' => 'read'], static function ($router): void {
    $router->get('/ships', [ShipController::class, 'index']);
    $router->get('/ships/{id:\d+}', [ShipController::class, 'show']);

    $router->get('/equipment', [EquipmentController::class, 'index']);
    $router->get('/equipment/{id:\d+}', [EquipmentController::class, 'show']);

    $router->get('/fleets', [FleetController::class, 'index']);
    $router->get('/fleets/{id:\d+}', [FleetController::class, 'show']);

    $router->get('/collection/stats', [CollectionController::class, 'stats']);
    $router->get('/collection/missing', [CollectionController::class, 'missing']);

    $router->get('/export/json', [ExportController::class, 'json']);
    $router->get('/export/csv', [ExportController::class, 'csv']);

    $router->get('/import/history', [ImportController::class, 'history']);
    $router->get('/sync/status', [SyncController::class, 'status']);

    $router->get('/reference/ships', [ReferenceController::class, 'index']);
    $router->get('/reference/ships/{game_id:\d+}', [ReferenceController::class, 'show']);
    $router->get('/reference/enums', [ReferenceController::class, 'enums']);
});

// --- Write (Android app) ------------------------------------------------------
$router->group('/api', ['auth' => 'write'], static function ($router) use ($importLimit): void {
    $router->post('/ships', [ShipController::class, 'store']);
    $router->put('/ships/{id:\d+}', [ShipController::class, 'update']);
    $router->delete('/ships/{id:\d+}', [ShipController::class, 'destroy']);

    $router->post('/equipment', [EquipmentController::class, 'store']);
    $router->put('/equipment/{id:\d+}', [EquipmentController::class, 'update']);
    $router->delete('/equipment/{id:\d+}', [EquipmentController::class, 'destroy']);

    $router->post('/fleets', [FleetController::class, 'store']);
    $router->put('/fleets/{id:\d+}', [FleetController::class, 'update']);
    $router->delete('/fleets/{id:\d+}', [FleetController::class, 'destroy']);

    $router->post('/import/json', [ImportController::class, 'json'], ['max_body' => $importLimit]);
    $router->post('/import/csv', [ImportController::class, 'csv'], ['max_body' => $importLimit]);
});

// --- Admin ----------------------------------------------------------------------
$router->group('/api', ['auth' => 'admin'], static function ($router) use ($importLimit): void {
    $router->post('/reference/sync', [ReferenceController::class, 'sync'], ['max_body' => $importLimit]);

    $router->get('/system/info', [SystemController::class, 'info']);
    $router->get('/system/tokens', [SystemController::class, 'tokens']);
    $router->post('/system/tokens', [SystemController::class, 'createToken']);
    $router->delete('/system/tokens/{id:\d+}', [SystemController::class, 'revokeToken']);
});

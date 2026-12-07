<?php
/**
 * API: graph-cycles.php
 * Fetches circular dependencies list, top hubs, unresolved imports, and external libraries.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$tab = $_GET['tab'] ?? 'all';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = min(100, max(10, (int)($_GET['per_page'] ?? 50)));

try {
    $graphService = new GraphService();

    if ($tab === 'cycles') {
        $cycles = $graphService->getCycles($projectId, $_GET['type'] ?? 'file');
        json_response(['ok' => true, 'data' => ['cycles' => $cycles]]);
    } elseif ($tab === 'hubs') {
        $hubs = $graphService->getTopHubs($projectId, 10);
        json_response(['ok' => true, 'data' => ['hubs' => $hubs]]);
    } elseif ($tab === 'unresolved') {
        $unresolved = $graphService->getUnresolvedImports($projectId, $page, $perPage);
        json_response(['ok' => true, 'data' => $unresolved]);
    } elseif ($tab === 'external') {
        $ext = $graphService->getExternalLibraries($projectId);
        json_response(['ok' => true, 'data' => ['libraries' => $ext]]);
    } else {
        // Return all tabs data for initial UI population
        $cycles = $graphService->getCycles($projectId, 'file');
        $hubs = $graphService->getTopHubs($projectId, 10);
        $unresolved = $graphService->getUnresolvedImports($projectId, 1, 50);
        $ext = $graphService->getExternalLibraries($projectId);

        json_response([
            'ok'   => true,
            'data' => [
                'cycles'     => $cycles,
                'hubs'       => $hubs,
                'unresolved' => $unresolved,
                'libraries'  => $ext,
            ],
        ]);
    }

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

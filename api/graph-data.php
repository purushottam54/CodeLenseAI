<?php
/**
 * API: graph-data.php
 * Fetches Cytoscape.js formatted node and edge data for dependency graph.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$filters = [
    'view'             => $_GET['view'] ?? 'file',
    'language'         => !empty($_GET['language']) ? trim($_GET['language']) : null,
    'folder'           => !empty($_GET['folder']) ? trim($_GET['folder']) : null,
    'include_external' => isset($_GET['include_external']) ? (bool)$_GET['include_external'] : true,
    'min_weight'       => isset($_GET['min_weight']) ? (int)$_GET['min_weight'] : 1,
    'cycles_only'      => !empty($_GET['cycles_only']),
    'hubs_only'        => !empty($_GET['hubs_only']),
    'max_nodes'        => isset($_GET['max_nodes']) ? (int)$_GET['max_nodes'] : 300,
    'search'           => !empty($_GET['search']) ? trim($_GET['search']) : '',
];

try {
    $graphService = new GraphService();
    $data = $graphService->getGraphData($projectId, $filters);

    json_response([
        'ok'   => true,
        'data' => $data,
    ]);

} catch (Throwable $e) {
    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}

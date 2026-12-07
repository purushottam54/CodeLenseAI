<?php
/**
 * API: graph-node.php
 * Fetches node inspector details (metrics, incoming/outgoing dependencies, and file symbols).
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
$nodeType  = trim($_GET['node_type'] ?? $_GET['type'] ?? '');
$nodeRef   = trim($_GET['node_ref'] ?? $_GET['ref'] ?? '');

if ($projectId <= 0 || empty($nodeType) || empty($nodeRef)) {
    json_response(['ok' => false, 'error' => 'Project ID, node_type, and node_ref are required.'], 400);
}

try {
    $graphService = new GraphService();
    $data = $graphService->getNodeDetails($projectId, $nodeType, $nodeRef);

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

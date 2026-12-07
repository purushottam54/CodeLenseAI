<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$view     = ($_GET['view'] ?? 'layers') === 'components' ? 'components' : 'layers';
$maxNodes = isset($_GET['max_nodes']) ? (int)$_GET['max_nodes'] : 150;

try {
    $svc = new ArchitectureService();
    json_response(['ok' => true, 'data' => $svc->getDiagram($projectId, $view, $maxNodes)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

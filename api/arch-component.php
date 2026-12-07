<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId   = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
$componentId = (int)($_GET['component_id'] ?? 0);
if ($projectId <= 0 || $componentId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID and Component ID are required.'], 400);
}

try {
    $svc = new ArchitectureService();
    json_response(['ok' => true, 'data' => $svc->getComponentDetails($projectId, $componentId)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

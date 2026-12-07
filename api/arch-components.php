<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$layer  = !empty($_GET['layer']) ? trim((string)$_GET['layer']) : null;
$search = !empty($_GET['search']) ? trim((string)$_GET['search']) : null;

try {
    $svc = new ArchitectureService();
    json_response(['ok' => true, 'data' => $svc->getComponents($projectId, $layer, $search)]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}

<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
if ($projectId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID is required.'], 400);
}

$severity = !empty($_GET['severity']) ? trim((string)$_GET['severity']) : null;
$type     = !empty($_GET['type']) ? trim((string)$_GET['type']) : null;

try {
    $svc = new ArchitectureService();
    json_response(['ok' => true, 'data' => ['findings' => $svc->getFindings($projectId, $severity, $type)]]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
}
